<?php

use App\Enums\EmailLinkType;
use App\Mail\AttendanceChangedMail;
use App\Mail\AttendanceListMail;
use App\Mail\RosterChangedMail;
use App\Mail\SetupReminderMail;
use App\Mail\VanDriverDatesChangedMail;
use App\Mail\VanDriverReminderMail;
use App\Models\Ensemble;
use App\Models\SetupGroup;
use App\Notifications\EmailLink;

function every_email(): array
{
    $termDate = make_term_date();
    $user = make_user();

    return [
        (string) (new AttendanceListMail($termDate, Ensemble::factory()->create()))->render(),
        (string) (new AttendanceChangedMail($termDate, Ensemble::factory()->create(), [['name' => 'Ann', 'from' => 'Unknown', 'to' => 'Attending']]))->render(),
        (string) (new RosterChangedMail(collect([['termDate' => $termDate, 'changes' => ['The van driver changed.']]])))->render(),
        (string) (new SetupReminderMail($termDate, SetupGroup::factory()->create()))->render(),
        (string) (new VanDriverReminderMail($termDate, $user))->render(),
        (string) (new VanDriverDatesChangedMail($user, collect([$termDate])))->render(),
        ...array_map(fn (EmailLinkType $type) => (string) (new EmailLink($type, 'token'))->toMail($user)->render(), EmailLinkType::cases()),
    ];
}

test('no email links to the Tabler demo or carries its placeholder text', function () {
    foreach (every_email() as $html) {
        expect($html)->not->toContain('tabler.io')
            ->not->toContain('utm_source')
            ->not->toContain('href="#"')
            ->not->toContain('preheader text')
            ->toContain('href="mailto:'.config('mail.from.address').'"')
            ->toContain('href="'.config('app.url').'"');
    }
});

test('emails show no social row until a link is set', function () {
    $html = (string) (new RosterChangedMail(collect([['termDate' => make_term_date(), 'changes' => []]])))->render();

    expect($html)->not->toContain('icons-gray-social');
});

test('emails show an icon for each social link that is set, and only those', function () {
    config(['app.readererer_social_links' => ['facebook' => 'https://facebook.com/riverside', 'youtube' => 'https://youtube.com/@riverside']]);

    $html = (string) (new RosterChangedMail(collect([['termDate' => make_term_date(), 'changes' => []]])))->render();

    expect($html)->toContain('href="https://facebook.com/riverside"')
        ->toContain('alt="Facebook"')
        ->toContain('href="https://youtube.com/@riverside"')
        ->toContain('alt="YouTube"')
        ->not->toContain('alt="Instagram"')
        ->not->toContain('alt="X"');
});

test('names that contain Markdown do not become links or images in emails', function () {
    $name = '[Log in again](https://phish.example) ![](https://tracker.example/p.png) https://phish.example www.phish.example a@phish.example';
    $user = make_user(attributes: ['first_name' => $name, 'last_name' => $name]);
    $group = SetupGroup::factory()->create(['name' => $name]);
    $termDate = make_term_date();

    $html = [
        (string) (new SetupReminderMail($termDate, $group))->render(),
        (string) (new VanDriverReminderMail($termDate, $user))->render(),
        (string) (new VanDriverDatesChangedMail($user, collect([$termDate])))->render(),
        (string) (new AttendanceChangedMail($termDate, Ensemble::factory()->create(['name' => $name]), [['name' => $user->name, 'from' => 'Unknown', 'to' => 'Attending']]))->render(),
    ];

    foreach ($html as $body) {
        expect($body)->not->toContain('href="https://phish')
            ->not->toContain('href="http://www.phish')
            ->not->toContain('mailto:a@phish')
            ->not->toContain('src="https://tracker');
    }
});

test('every email footer names the site and its host', function () {
    config(['app.name' => 'Riverside Band', 'app.url' => 'https://qa.riverside.example']);

    foreach (every_email() as $html) {
        expect($html)->toContain('Riverside Band (qa.riverside.example). All rights reserved.');
    }
});
