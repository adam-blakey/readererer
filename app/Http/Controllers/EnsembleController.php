<?php

namespace App\Http\Controllers;

use App\Enums\UserRole;
use App\Http\Requests\StoreEnsembleRequest;
use App\Http\Requests\UpdateEnsembleLoginRequest;
use App\Http\Requests\UpdateEnsembleRequest;
use App\Models\Ensemble;
use App\Models\User;
use App\Models\UserEnsemble;
use App\Traits\ShowEnsemble;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class EnsembleController extends Controller
{
    public function __construct()
    {
        $this->authorizeResource(Ensemble::class);
    }

    public function index()
    {
        $query = Ensemble::query();
        $query->when(request('with_trashed'), fn ($query) => $query->withTrashed())->search(request('search'));
        $ensembles = $query->with(['admins'])->withCount('users')->autosort()->paginate(per_page())->withQueryString();

        return view('auto-entities.index', [
            'entities' => $ensembles,
            'page_name' => __('Ensembles'),
            'page_subname' => __('Ensemble overview'),
            'create_entity' => request()->user()->can('create', Ensemble::class) ? [
                'route' => 'ensembles.create',
                'name' => __('ensemble'),
            ] : null,
        ]);
    }

    public function create(): View
    {
        $fields = get_create_fields(new Ensemble);

        return view('auto-entities.form', [
            'page_name' => __('Ensembles'),
            'page_subname' => __('Create new ensemble'),
            'update' => false,
            'fields' => $fields,
            'form_route' => route('ensembles.store'),
        ]);
    }

    public function store(StoreEnsembleRequest $request): RedirectResponse
    {
        $attributes = $request->validated();
        $admins = Arr::pull($attributes, 'admins') ?? [];

        $ensemble = new Ensemble($attributes);
        $ensemble->slug = Str::slug($attributes['name'], '_');
        $ensemble->save();
        $ensemble->admins()->sync($admins);
        $ensemble->createSharedLogin();

        return to_route('ensembles.show', $ensemble)->with('status', __('Record created.'));
    }

    use ShowEnsemble;

    public function edit(Ensemble $ensemble)
    {
        return view('ensembles.edit', [
            'ensemble' => $ensemble->loadMembers(),
            'admins_field' => get_create_fields($ensemble)['admins'],
            'page_name' => __('Edit :name', ['name' => $ensemble->name]),
        ]);
    }

    public function update(UpdateEnsembleRequest $request, Ensemble $ensemble): RedirectResponse
    {
        $ensemble->name = $request->validated('name');
        $ensemble->short_name = $request->validated('short_name');
        $ensemble->slug = $request->validated('slug');
        $ensemble->seating_plan_enabled = $request->boolean('seating_plan_enabled', $ensemble->seating_plan_enabled);
        $ensemble->show = $request->boolean('show', $ensemble->show);
        $ensemble->applyImageInput($request->file('image'), $request->boolean('remove_image'));
        $ensemble->save();

        if ($request->has('admins')) {
            $ensemble->admins()->sync([...array_filter($request->validated('admins') ?? []), ...$ensemble->admins()->onlyTrashed()->pluck('users.id')]);
        }

        return to_route('ensembles.show', $ensemble)->with('status', __('Changes saved.'));
    }

    public function destroy(Ensemble $ensemble)
    {
        $ensemble->delete();

        return redirect()->back()->with('status', __('Record deleted.'));
    }

    public function restore(Ensemble $ensemble)
    {
        $ensemble->restore();

        return redirect()->back()->with('status', __('Restored.'));
    }

    public function updateLogin(UpdateEnsembleLoginRequest $request, Ensemble $ensemble): RedirectResponse
    {
        $login = $ensemble->sharedLogin();
        $login->forceFill($request->safe()->only(['username']));

        if ($request->filled('password')) {
            $login->forceFill(['password' => $request->validated('password')]);
        }

        $login->save();

        if ($request->filled('password')) {
            $login->endSessions();
        }

        Log::notice('Ensemble login updated', ['ensemble_id' => $ensemble->id, 'user_id' => $login->id, 'password_set' => $request->filled('password')]);

        return to_route('ensembles.show', $ensemble)->with('status', __('The shared login has been saved.'));
    }

    public function members(Ensemble $ensemble): View
    {
        return view('ensembles.members', [
            'ensemble' => $ensemble->loadMembers(),
            'page_name' => $ensemble->name,
            'page_subname' => __('Members'),
        ]);
    }

    public function addMember(Ensemble $ensemble)
    {
        $validated = request()->validate([
            'user_id' => ['required', Rule::exists('users', 'id')->whereNot('role', UserRole::Ensemble->value)->whereNull('deleted_at')],
            'instrument_family_id' => 'required|exists:instrument_families,id',
            'seat_row' => ['nullable', 'regex:/^[A-Z]{1,10}$/'],
            'seat_column' => ['nullable', 'integer', 'min:1'],
        ]);

        if ($ensemble->users()->where('users.id', $validated['user_id'])->exists()) {
            return redirect()->back()->with('warning', __('User is already a member of that ensemble.'));
        }

        $seat = $ensemble->seating_plan_enabled
            ? ['seat_row' => $validated['seat_row'] ?? null, 'seat_column' => $validated['seat_column'] ?? null]
            : ['seat_row' => null, 'seat_column' => null];

        $ensemble->users()->attach($validated['user_id'], array_merge([
            'instrument_family_id' => $validated['instrument_family_id'],
        ], $seat));

        return redirect()->back()->with('status', __('User added to ensemble.'));
    }

    public function removeMember(Ensemble $ensemble, User $user)
    {
        $pivot = UserEnsemble::where('user_id', $user->id)
            ->where('ensemble_id', $ensemble->id)
            ->where(UserEnsemble::heldBetween(today()))
            ->firstOrFail();

        $pivot->delete();

        return redirect()->back()->with('status', __('User removed from ensemble.'));
    }
}
