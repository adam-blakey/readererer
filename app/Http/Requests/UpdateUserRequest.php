<?php

namespace App\Http\Requests;

use App\Enums\UserRole;
use App\Features\EditableUsernames;
use App\Models\User;
use App\Rules\UniqueEmail;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;
use Laravel\Pennant\Feature;

class UpdateUserRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        $rules = [
            'first_name' => ['required', 'string', 'max:255'],
            'last_name' => ['required', 'string', 'max:255'],
            'phone_number' => ['nullable', 'string', 'max:255'],
            'address_line1' => ['nullable', 'string', 'max:255'],
            'address_line2' => ['nullable', 'string', 'max:255'],
            'address_city' => ['nullable', 'string', 'max:255'],
            'address_post_code' => ['nullable', 'string', 'max:255'],
            'emergency_contact_name' => ['nullable', 'string', 'max:255'],
            'emergency_contact_number' => ['nullable', 'string', 'max:255'],
            'emergency_contact_relationship' => ['nullable', 'string', 'max:255'],
            'emergency_contact_address_line1' => ['nullable', 'string', 'max:255'],
            'emergency_contact_address_line2' => ['nullable', 'string', 'max:255'],
            'emergency_contact_address_city' => ['nullable', 'string', 'max:255'],
            'emergency_contact_address_post_code' => ['nullable', 'string', 'max:255'],
            'date_of_birth' => ['nullable', 'date', 'before:tomorrow'],
            'has_photo_permission' => ['sometimes', 'boolean'],
            'is_gift_aiding_subs' => ['sometimes', 'boolean'],
            'image' => ['nullable', 'image', 'mimes:jpeg,png,webp', 'dimensions:max_width=6000,max_height=6000', 'max:'.config('app.readererer_image_max_kilobytes')],
            'remove_image' => ['sometimes', 'boolean'],
        ];

        $rules['email'] = ['nullable', 'email', 'max:255', new UniqueEmail($this->route('user'))];

        if ($this->user()->can('manage', $this->route('user'))) {
            if ($this->user()->isNot($this->route('user'))) {
                $rules['role'] = ['required', Rule::enum(UserRole::class)->only(UserRole::assignableBy($this->user()))];
            }
            if (Feature::active(EditableUsernames::class)) {
                $rules['username'] = ['required', 'string', 'max:255', 'regex:/^[A-Za-z0-9._-]+$/', Rule::unique('users', 'username')->ignore($this->route('user'))];
            }
            $rules['setup_groups'] = ['nullable', 'array'];
            $rules['setup_groups.*'] = ['exists:setup_groups,id'];
        }

        return $this->user()->can('viewDetails', $this->route('user')) ? $rules : Arr::except($rules, Arr::flatten(User::OPTIONAL_FIELDS));
    }
}
