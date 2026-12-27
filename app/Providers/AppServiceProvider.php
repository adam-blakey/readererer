<?php

namespace App\Providers;

use App\Contracts\EmailSender;
use App\Enums\EmailStatus;
use App\Enums\UserRole;
use App\Features\ModeratorsManageRecords;
use App\Logging\NightwatchFailure;
use App\Logging\NightwatchRedaction;
use App\Models\EmailLog;
use App\Models\User;
use App\Notifications\EmailChange;
use App\Notifications\EmailLink;
use App\Services\EmailSenders\LogEmailSender;
use App\Services\EmailSenders\SmtpEmailSender;
use App\Settings\GeneralSettings;
use App\Settings\TolerantSettingsRepository;
use App\Support\MigrationCopy;
use App\Support\MysqlBackupDumper;
use App\Support\SqliteBackupDumper;
use App\Translation\TerminologyLoader;
use Barryvdh\Debugbar\Facades\Debugbar;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Contracts\Translation\Loader;
use Illuminate\Contracts\Validation\UncompromisedVerifier;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\MigrationsStarted;
use Illuminate\Foundation\AliasLoader;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Mail\SentMessage;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\NotPwnedVerifier;
use Illuminate\Validation\Rules\Password;
use Laravel\Nightwatch\Core as Nightwatch;
use Laravel\Nightwatch\Facades\Nightwatch as NightwatchFacade;
use Laravel\Pennant\Feature;
use Laravel\Pulse\Facades\Pulse;
use Spatie\Backup\Tasks\Backup\DbDumperFactory;
use Spatie\LaravelSettings\SettingsRepositories\DatabaseSettingsRepository;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $loader = AliasLoader::getInstance();
        $loader->alias('Debugbar', Debugbar::class);

        $this->app->register(FakerServiceProvider::class);

        $this->app->bind(DatabaseSettingsRepository::class, TolerantSettingsRepository::class);
        $this->app->bind(EmailSender::class, fn () => config('app.readererer_log_emails') ? new LogEmailSender : new SmtpEmailSender);
        // Laravel waits 30 seconds for Pwned Passwords before accepting the password; a hanging API should not stall a save that long.
        $this->app->extend(UncompromisedVerifier::class, fn ($verifier, $app) => new NotPwnedVerifier($app[HttpFactory::class], 5));

        // The monitoring page replaces Pulse's own dashboard, whose inline scripts the Content Security Policy blocks.
        Pulse::ignoreRoutes();

        $this->app->extend('translation.loader', fn (Loader $loader) => new TerminologyLoader($loader));
    }

    public function boot(): void
    {
        GeneralSettings::applyToConfig();
        DbDumperFactory::extend('sqlite', fn () => new SqliteBackupDumper);
        DbDumperFactory::extend('mysql', fn () => new MysqlBackupDumper);
        DbDumperFactory::extend('mariadb', fn () => new MysqlBackupDumper);
        Event::listen(MigrationsStarted::class, MigrationCopy::class);
        Password::defaults(fn () => Password::min(12)->uncompromised());
        $this->optimizes(optimize: 'cloudflare:refresh-ips', key: 'cloudflare');

        if (config('nightwatch.base_url')) {
            // The agent reads its server only from $_SERVER, which .env no longer fills once config is cached.
            $_SERVER['NIGHTWATCH_BASE_URL'] = config('nightwatch.base_url');
        }

        $nightwatch = $this->app->make(Nightwatch::class);

        if (! config('app.readererer_analytics')) {
            // Nightwatch reads its config before the settings are applied, so the opt-out samples nothing instead.
            $nightwatch->config['sampling'] = array_fill_keys(array_keys($nightwatch->config['sampling']), 0.0);
        }

        NightwatchFacade::handleUnrecoverableExceptionsUsing(NightwatchFailure::note(...));

        $nightwatch->user(NightwatchRedaction::user(...));
        $nightwatch->redactRequests(NightwatchRedaction::request(...));
        $nightwatch->redactOutgoingRequests(NightwatchRedaction::outgoingRequest(...));
        $nightwatch->redactCommands(NightwatchRedaction::command(...));
        $nightwatch->redactExceptions(NightwatchRedaction::exception(...));

        Event::listen(Login::class, function (Login $event) {
            // First, because the user is already signed in: an exception before this would skip their two-factor check.
            if ($event->user->hasTwoFactor()) {
                session()->put('two_factor.pending', true);
            }

            User::withoutTimestamps(fn () => $event->user->forceFill(['last_login_at' => now()])->save());
            Log::info('User logged in', ['user_id' => $event->user->getAuthIdentifier(), 'remember' => $event->remember]);
        });
        Event::listen(Failed::class, fn (Failed $event) => Log::warning('Login failed', [
            'user_id' => $event->user?->getAuthIdentifier(),
            'identifier_hash' => substr(hash_hmac('sha256', strtolower(trim((string) ($event->credentials['username'] ?? $event->credentials['email'] ?? ''))), (string) config('app.key')), 0, 12),
        ]));
        Event::listen(Lockout::class, fn () => Log::warning('Login locked out after too many attempts'));
        // Mailables sent by EmailDispatcher record themselves; this records notifications, without a snapshot as they carry single-use links.
        Event::listen(NotificationSent::class, function (NotificationSent $event) {
            if ($event->channel !== 'mail' || ! $event->response instanceof SentMessage) {
                return;
            }

            $message = $event->response->getOriginalMessage();
            $log = EmailLog::create([
                'mailable_class' => $event->notification::class,
                'mailable_args' => $event->notification instanceof EmailLink ? ['type' => $event->notification->type->name] : null,
                'subject' => $message->getSubject(),
                'status' => EmailStatus::Sent,
            ]);

            // An address change is also mailed to an address no account holds, but it is still that member's personal data.
            $user = $event->notification instanceof EmailChange ? $event->notification->user : $event->notifiable;

            foreach ($message->getTo() as $address) {
                $log->recipients()->create([
                    'user_id' => $user instanceof User ? $user->id : null,
                    'name' => $event->notifiable instanceof User ? $event->notifiable->name : ($address->getName() ?: null),
                    'email' => $address->getAddress(),
                    'status' => EmailStatus::Sent,
                ]);
            }

            Log::info('Sent utility email.', ['email_log_id' => $log->id, 'notification' => $event->notification::class, 'subject' => $log->subject]);
        });
        Event::listen(PasswordReset::class, fn (PasswordReset $event) => Log::info('Password reset', ['user_id' => $event->user->getAuthIdentifier()]));

        Feature::discover();

        if (str_starts_with((string) config('app.url'), 'https://')) {
            URL::forceScheme('https');
        }

        Context::add('site', parse_url((string) config('app.url'), PHP_URL_HOST));

        Paginator::defaultView('pagination::default');

        Gate::define('view.dashboard', function (User $user) {
            return true;
        });

        Gate::define('claim.accounts', function (User $user) {
            return $user->role === UserRole::Ensemble;
        });

        Gate::define('view.settings', function (User $user) {
            return $user->role->value >= UserRole::Moderator->value;
        });

        Gate::define('edit.settings', function (User $user) {
            return $user->role === UserRole::Admin;
        });

        Gate::define('manage.records', function (User $user) {
            return $user->role === UserRole::Admin
                || ($user->role === UserRole::Moderator && Feature::for($user)->active(ModeratorsManageRecords::class));
        });

        Gate::define('view.notifications', function (User $user) {
            return $user->role->value >= UserRole::Moderator->value;
        });

        Gate::define('send.notifications', function (User $user) {
            return $user->role === UserRole::Admin;
        });

        Model::preventSilentlyDiscardingAttributes(config('app.env') == 'local');
    }
}
