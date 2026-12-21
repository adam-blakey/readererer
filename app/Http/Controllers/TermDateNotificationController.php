<?php

namespace App\Http\Controllers;

use App\Mail\AttendanceListMail;
use App\Mail\SetupReminderMail;
use App\Mail\VanDriverReminderMail;
use App\Models\EmailLog;
use App\Models\TermDate;
use App\Models\User;
use App\Services\EmailDispatcher;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class TermDateNotificationController extends Controller
{
    public const PREVIEWS = [
        'attendance-list' => AttendanceListMail::class,
        'setup-reminder' => SetupReminderMail::class,
        'van-driver-reminder' => VanDriverReminderMail::class,
    ];

    public function __construct(private EmailDispatcher $dispatcher) {}

    /** The rendered email a send button's modal shows, fetched when the modal opens rather than with the page. */
    public function preview(Request $request, TermDate $termDate, string $mailable): Response
    {
        $class = self::PREVIEWS[$mailable];

        abort_unless(config('app.readererer_email_previews'), 404);
        abort_if($class === SetupReminderMail::class && ! config('app.readererer_setup_groups'), 404);
        abort_if($class === VanDriverReminderMail::class && ! config('app.readererer_van_drivers'), 404);

        $args = null;

        if ($class === AttendanceListMail::class) {
            $args = ['ensemble_id' => $request->integer('ensemble')];
            abort_unless($termDate->notifiedEnsembles()->contains('id', $args['ensemble_id']), 404);
        }

        $preview = (new EmailLog(['mailable_class' => $class, 'mailable_args' => $args]))->setRelation('termDate', $termDate)->resendableMailable();

        abort_if($preview === null, 404);

        return response($preview->render());
    }

    /** Email each ensemble's attendance list to its admins: the concert's ensembles, or every ensemble for a rehearsal. */
    public function sendAttendanceList(TermDate $termDate): RedirectResponse
    {
        if ($termDate->sendsNoEmails()) {
            return back()->with('warning', __('This date is only for hidden ensembles, so no emails are sent for it.'));
        }

        $logs = collect();

        foreach ($termDate->notifiedEnsembles() as $ensemble) {
            $recipients = $termDate->attendanceListRecipients($ensemble);

            if ($recipients->isNotEmpty()) {
                $logs->push($this->dispatcher->send($termDate, $recipients, fn (?User $recipient = null) => new AttendanceListMail($termDate, $ensemble, $recipient), ['ensemble_id' => $ensemble->id]));
            }
        }

        if ($logs->isEmpty()) {
            return back()->with('warning', __('There are no ensemble admins with an email address to send the attendance list to.'));
        }

        $recipients = $logs->sum(fn (EmailLog $log) => $log->recipients()->count());
        $failed = $logs->sum(fn (EmailLog $log) => $log->failedRecipients()->count());

        return $failed === 0
            ? back()->with('status', trans_choice('Attendance list sent to :count recipient.|Attendance list sent to :count recipients.', $recipients))
            : back()->with('error', trans_choice('The email could not be sent to :count recipient. See Notifications for the error.|The email could not be sent to :count of :total recipients. See Notifications for the errors.', $failed, ['total' => $recipients]));
    }

    /** Email a setup reminder to the members and van drivers of the date's setup group. */
    public function sendSetupReminder(TermDate $termDate): RedirectResponse
    {
        abort_unless(config('app.readererer_setup_groups'), 404);

        if ($termDate->sendsNoEmails()) {
            return back()->with('warning', __('This date is only for hidden ensembles, so no emails are sent for it.'));
        }

        $setupGroup = $termDate->setup_group;

        if ($setupGroup === null) {
            return back()->with('warning', __('This date has no setup group, so there is nobody to remind.'));
        }

        $recipients = $termDate->setupReminderRecipients();

        if ($recipients->isEmpty()) {
            return back()->with('warning', __('The setup group has no members or van drivers with an email address.'));
        }

        $log = $this->dispatcher->send($termDate, $recipients, fn () => new SetupReminderMail($termDate, $setupGroup));

        return $this->emailSent($log, trans_choice('Setup reminder sent to :count recipient.|Setup reminder sent to :count recipients.', $recipients->count()));
    }

    /** Email the date's van driver: the one assigned, or inferred from the setup group's rotation. */
    public function sendVanDriverReminder(TermDate $termDate): RedirectResponse
    {
        abort_unless(config('app.readererer_van_drivers'), 404);

        if ($termDate->sendsNoEmails()) {
            return back()->with('warning', __('This date is only for hidden ensembles, so no emails are sent for it.'));
        }

        $driver = $termDate->inferred_van_driver;

        if ($driver === null) {
            return back()->with('warning', __('This date has no van driver to remind.'));
        }

        if (blank($driver->email)) {
            return back()->with('warning', __('The van driver has no email address.'));
        }

        $log = $this->dispatcher->send($termDate, collect([$driver]), fn () => new VanDriverReminderMail($termDate, $driver));

        return $this->emailSent($log, __('Van driver reminder sent to :name.', ['name' => $driver->name]));
    }
}
