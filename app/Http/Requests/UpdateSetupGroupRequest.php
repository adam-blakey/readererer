<?php

namespace App\Http\Requests;

use App\Enums\Color;
use App\Enums\UserRole;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum;

class UpdateSetupGroupRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'week' => ['required', 'integer', 'min:0', 'max:10'],
            'color' => ['required', new Enum(Color::class)],
            'mailing_list_email' => ['nullable', 'email', 'max:255'],
            'van_drivers' => ['nullable', 'array'],
            'van_drivers.*' => [Rule::exists('users', 'id')->whereNot('role', UserRole::Ensemble->value)->whereNull('deleted_at')],
            'members' => ['nullable', 'array'],
            'members.*' => [Rule::exists('users', 'id')->whereNot('role', UserRole::Ensemble->value)->whereNull('deleted_at')],
        ];
    }
}
