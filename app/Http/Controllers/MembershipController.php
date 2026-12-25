<?php

namespace App\Http\Controllers;

use App\Models\UserEnsemble;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class MembershipController extends Controller
{
    public function edit(Request $request, UserEnsemble $membership): View
    {
        $ending = $request->boolean('end') && $membership->ends_on === null;
        $field = ['type' => 'date', 'required' => false, 'width' => 6];

        return view('auto-entities.form', [
            'page_name' => __('Edit membership'),
            'page_subname' => __(':member in :ensemble', ['member' => $membership->user->name, 'ensemble' => $membership->ensemble->name]),
            'update' => true,
            'prefilled' => $ending,
            'fields' => [
                'starts_on' => $field + [
                    'label' => __('Start date'),
                    'icon' => 'calendar-plus',
                    'value' => $membership->starts_on,
                    'help' => __('Leave empty if it is not known.'),
                ],
                'ends_on' => $field + [
                    'label' => __('Last day'),
                    'icon' => 'calendar-minus',
                    'value' => $ending ? today() : $membership->ends_on,
                    'help' => __('The last day they are a member. Leave empty while they have no plans to leave.'),
                ],
            ],
            'form_route' => route('memberships.update', $membership),
            'below' => 'ensembles.delete-membership',
            'membership' => $membership,
        ]);
    }

    public function update(Request $request, UserEnsemble $membership): RedirectResponse
    {
        $membership->fill($request->validate([
            'starts_on' => ['nullable', 'date'],
            'ends_on' => ['nullable', 'date', Rule::when($request->filled('starts_on'), 'after_or_equal:starts_on')],
        ], attributes: ['starts_on' => __('Start date'), 'ends_on' => __('Last day')]));

        if ($membership->clashes()) {
            throw ValidationException::withMessages(['starts_on' => UserEnsemble::clashMessage()]);
        }

        $membership->save();

        return $this->toUser($membership)->with('status', __('Changes saved.'));
    }

    public function destroy(UserEnsemble $membership): RedirectResponse
    {
        $membership->delete();
        Log::notice('Membership deleted', ['user_id' => $membership->user_id, 'ensemble_id' => $membership->ensemble_id]);

        return $this->toUser($membership)->with('status', __('Membership deleted.'));
    }

    private function toUser(UserEnsemble $membership): RedirectResponse
    {
        return to_route('users.show', [$membership->user] + ($membership->user->trashed() ? ['with_trashed' => 1] : []));
    }
}
