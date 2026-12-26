<?php

namespace App\Http\Requests;

use App\Enums\UserRole;
use App\Features\MembershipDates;
use App\Rules\UniqueEmail;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Laravel\Pennant\Feature;

class StoreUserRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        $choose_ensemble = single_ensemble() === null;

        return [
            ...($choose_ensemble ? ['ensemble' => ['nullable', 'exists:ensembles,id']] : []),
            ...(single_ensemble() !== null || $choose_ensemble ? [
                'seat_row' => ['nullable', 'regex:/^[A-Z]{1,10}$/'],
                'seat_column' => ['nullable', 'integer', 'min:1'],
                ...(Feature::active(MembershipDates::class) ? ['starts_on' => ['nullable', 'date']] : []),
            ] : []),
            'first_name' => ['required', 'string', 'max:255'],
            'last_name' => ['required', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255', new UniqueEmail],
            'role' => ['required', Rule::enum(UserRole::class)->only(UserRole::assignableBy($this->user()))],
            'setup_groups' => ['nullable', 'array'],
            'setup_groups.*' => ['exists:setup_groups,id'],
            'instrument_family' => [Rule::requiredIf(fn () => single_ensemble() !== null || ($choose_ensemble && filled($this->input('ensemble')))), 'nullable', 'exists:instrument_families,id'],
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
        ];
    }
}
