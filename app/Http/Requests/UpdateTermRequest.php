<?php

namespace App\Http\Requests;

use App\Enums\UserRole;
use App\Models\TermDate;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateTermRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('update', $this->term);
    }

    protected function prepareForValidation(): void
    {
        if (is_array($this->input('term_dates'))) {
            $this->merge(['term_dates' => normalise_date_types(normalise_row_times($this->input('term_dates'), TermDate::DAY_TIMES))]);
        }
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        $single = single_ensemble();

        return [
            'name' => 'required|string|max:255',
            'slug' => ['required', 'string', 'max:255', Rule::unique('terms', 'slug')->ignore($this->term)],
            'location_id' => 'nullable|integer|exists:locations,id',
            'hidden' => 'sometimes|boolean',

            'term_dates' => 'array',
            'term_dates.*.id' => 'nullable|integer',
            'term_dates.*.name' => 'nullable|string|max:255',
            'term_dates.*.start_datetime' => 'required|date',
            'term_dates.*.end_datetime' => 'required|date',
            'term_dates.*.type' => 'required|in:rehearsal,concert',
            'term_dates.*.ensemble_ids' => 'required_if:term_dates.*.type,concert|array',
            'term_dates.*.ensemble_ids.*' => ['integer', 'exists:ensembles,id', ...($single ? [Rule::in([$single->id])] : [])],
            'term_dates.*.rehearsal_ensemble_options' => 'array',
            'term_dates.*.rehearsal_ensemble_options.*' => 'integer|exists:ensembles,id',
            'term_dates.*.rehearsal_ensemble_ids' => 'required_with:term_dates.*.rehearsal_ensemble_options|array',
            'term_dates.*.rehearsal_ensemble_ids.*' => 'integer|exists:ensembles,id',
            'term_dates.*.setup_group_id' => 'nullable|integer|exists:setup_groups,id',
            'term_dates.*.van_driver_id' => ['nullable', 'integer', Rule::exists('users', 'id')->whereNot('role', UserRole::Ensemble->value)],
            'term_dates.*.time_tbc' => 'sometimes|boolean',
            'term_dates.*.location_id' => 'nullable|integer|exists:locations,id',
            'term_dates.*.location_tbc' => 'sometimes|boolean',
            'term_dates.*.description' => 'nullable|string|max:5000',
            'term_dates.*.concert_order' => 'nullable|string|max:5000',
            'term_dates.*.dress_code_id' => 'nullable|integer|exists:dress_codes,id',
            'term_dates.*.arrival_time' => 'nullable|date_format:H:i',
            'term_dates.*.rehearsal_start_time' => 'nullable|date_format:H:i|required_with:term_dates.*.rehearsal_end_time',
            'term_dates.*.rehearsal_end_time' => 'nullable|date_format:H:i|after:term_dates.*.rehearsal_start_time',
        ];
    }

    public function messages(): array
    {
        return [
            'term_dates.*.ensemble_ids.required_if' => __('Tick at least one ensemble for the concert.'),
            'term_dates.*.rehearsal_ensemble_ids.required_with' => __('Tick at least one ensemble for the rehearsal.'),
        ];
    }
}
