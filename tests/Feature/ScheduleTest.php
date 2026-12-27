<?php

use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Mail;

test('no scheduled task starts a process of its own, as the host disables proc_open', function () {
    expect(app(Schedule::class)->events())->not->toBeEmpty()->each->toBeInstanceOf(CallbackEvent::class);
});

test('a scheduled command runs in the scheduler and reports a failure by name', function () {
    Mail::fake();
    $event = collect(app(Schedule::class)->events())->firstWhere('description', 'reminders:send');

    $event->run(app());
    expect($event->exitCode)->toBe(0);

    Artisan::shouldReceive('call')->with('reminders:send')->andReturn(1);
    expect(fn () => $event->run(app()))->toThrow(RuntimeException::class, 'reminders:send');
});
