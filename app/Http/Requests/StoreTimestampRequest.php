<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreTimestampRequest extends FormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $timestamp = $this->route('timestamp');
        $editingMidnightEnd = $timestamp?->endsAtNextMidnight() && $this->input('ended_at') === '23:59';

        return [
            'type' => ['required', 'in:break,work'],
            'started_at' => ['required', 'date_format:H:i', ...($editingMidnightEnd ? [] : ['before:ended_at'])],
            'ended_at' => [Rule::requiredIf((bool) $timestamp?->ended_at), 'date_format:H:i', ...($editingMidnightEnd ? [] : ['after:started_at'])],
            'description' => ['nullable', 'string'],
            'project_id' => ['nullable', 'exists:projects,id'],
            'billable' => ['sometimes', 'boolean', Rule::when((bool) $timestamp?->paid, ['accepted'])],
        ];
    }

    public function messages(): array
    {
        return [
            'billable.accepted' => __('app.remove the paid mark first.'),
        ];
    }
}
