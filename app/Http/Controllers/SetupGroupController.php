<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreSetupGroupRequest;
use App\Http\Requests\UpdateSetupGroupRequest;
use App\Models\SetupGroup;
use App\Models\User;
use App\Services\VanDriverRota;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Arr;
use Illuminate\View\View;

class SetupGroupController extends Controller
{
    public function __construct()
    {
        $this->authorizeResource(SetupGroup::class, 'setupGroup');
    }

    public function index(): View
    {
        $query = SetupGroup::query();
        $query->when(request('with_trashed'), fn ($query) => $query->withTrashed())->search(request('search'));
        $setupGroups = $query->autosort()->paginate(per_page())->withQueryString();

        return view('auto-entities.index', [
            'entities' => $setupGroups,
            'page_name' => __('Setup groups'),
            'page_subname' => __('Setup groups overview'),
            'create_entity' => [
                'route' => 'setupgroups.create',
                'name' => __('setup group'),
            ],
        ]);
    }

    public function create(): View
    {
        $dummy = new SetupGroup;
        $fields = get_create_fields($dummy);

        if (! config('app.readererer_van_drivers')) {
            unset($fields['van_drivers']);
        }

        $this->addMembersField($fields, $dummy);

        return view('auto-entities.form', [
            'page_name' => __('Setup groups'),
            'page_subname' => __('Create new setup group'),
            'update' => false,
            'fields' => $fields,
            'form_route' => route('setupgroups.store'),
        ]);
    }

    public function store(StoreSetupGroupRequest $request): RedirectResponse
    {
        $attributes = $request->validated();

        $van_drivers = Arr::pull($attributes, 'van_drivers') ?? [];
        $members = Arr::pull($attributes, 'members') ?? [];
        $setup_group = SetupGroup::create($attributes);
        $setup_group->members()->sync($members);

        $setup_group->van_drivers()->sync($van_drivers);

        return to_route('setupgroups.show', $setup_group)->with('status', __('Record created.'));
    }

    public function edit(SetupGroup $setupGroup): View
    {
        $fields = get_create_fields($setupGroup);

        if (config('app.readererer_van_drivers')) {
            $fields['van_drivers']['options'] = $fields['van_drivers']['options']->sortBy('first_name');
        } else {
            unset($fields['van_drivers']);
        }

        $this->addMembersField($fields, $setupGroup);

        return view('auto-entities.form', [
            'page_name' => __('Setup groups'),
            'page_subname' => __('Update setup group'),
            'update' => true,
            'fields' => $fields,
            'form_route' => route('setupgroups.update', $setupGroup),
        ]);
    }

    public function update(UpdateSetupGroupRequest $request, SetupGroup $setupGroup, VanDriverRota $rota): RedirectResponse
    {
        $attributes = $request->validated();

        $van_drivers = Arr::pull($attributes, 'van_drivers') ?? [];
        $members = Arr::pull($attributes, 'members') ?? [];
        $setupGroup->update($attributes);
        $setupGroup->members()->sync([...$members, ...$setupGroup->members()->onlyTrashed()->pluck('users.id')]);

        if (config('app.readererer_van_drivers')) {
            $van_drivers = [...$van_drivers, ...$setupGroup->van_drivers()->onlyTrashed()->pluck('users.id')];
            $rota->notifyingChanges(fn () => $setupGroup->van_drivers()->sync($van_drivers));
        }

        return to_route('setupgroups.show', $setupGroup)->with('status', __('Changes saved.'));
    }

    public function show(SetupGroup $setupGroup): View
    {
        return view('auto-entities.show', [
            'entity' => $setupGroup,
            'page_name' => __('Setup groups'),
            'page_subname' => $setupGroup->label,
            'edit_route' => 'setupgroups.edit',
            'destroy_route' => 'setupgroups.destroy',
            'restore_route' => 'setupgroups.restore',
        ]);
    }

    public function destroy(SetupGroup $setupGroup, VanDriverRota $rota): RedirectResponse
    {
        $rota->notifyingChanges(fn () => $setupGroup->delete());

        return redirect()->back()->with('status', __('Record deleted.'));
    }

    public function restore(SetupGroup $setupGroup, VanDriverRota $rota): RedirectResponse
    {
        $rota->notifyingChanges(fn () => $setupGroup->restore());

        return redirect()->back()->with('status', __('Restored.'));
    }

    private function addMembersField(array &$fields, SetupGroup $setupGroup): void
    {
        $fields['members'] = [
            'label' => __('Members'),
            'type' => 'class',
            'required' => false,
            'icon' => $setupGroup->getIconForAttribute('members'),
            'value' => $setupGroup->members,
            'options' => User::withoutSharedLogins()->get()->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)->values(),
            'default_option' => null,
            'select_multiple' => true,
            'width' => 12,
        ];
    }
}
