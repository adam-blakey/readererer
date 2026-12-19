<?php

namespace App\Console\Commands;

use App\Enums\UserRole;
use App\Models\User;
use App\Rules\UniqueEmail;
use Illuminate\Console\Command;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Throwable;

class CreateUser extends Command
{
    protected $signature = 'user:create
        {first_name : The user\'s first name}
        {last_name : The user\'s last name}
        {email : The user\'s email address}
        {--role=member : guest, member, moderator or admin}';

    protected $description = 'Create a user and print their temporary password';

    public function handle(): int
    {
        $roles = array_map(fn (UserRole $role) => strtolower($role->name), array_filter(UserRole::cases(), fn (UserRole $role) => $role !== UserRole::Ensemble));
        $input = $this->arguments() + ['role' => strtolower($this->option('role')), 'password' => Str::password(16)];

        $validator = Validator::make($input, [
            'first_name' => ['required', 'string', 'max:255'],
            'last_name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', new UniqueEmail],
            'role' => ['required', Rule::in($roles)],
            'password' => [Password::defaults()],
        ]);

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $error) {
                $this->error($error);
            }

            return self::FAILURE;
        }

        $password = $input['password'];

        $user = retry(3, fn () => User::forceCreate([
            'first_name' => $input['first_name'],
            'last_name' => $input['last_name'],
            'email' => $input['email'],
            'role' => UserRole::cases()[array_search($input['role'], $roles)],
            'password' => $password,
            'must_change_password' => true,
            'username' => User::generateUniqueUsername($input['first_name'], $input['last_name']),
        ]), when: fn (Throwable $exception) => $exception instanceof UniqueConstraintViolationException);

        $this->info("Created {$user->role->name} {$user->name}.");
        $this->line("Username: {$user->username}");
        $this->line('Temporary password: '.OutputFormatter::escape($password));

        return self::SUCCESS;
    }
}
