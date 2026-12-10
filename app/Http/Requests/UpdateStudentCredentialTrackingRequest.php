<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateStudentCredentialTrackingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * Delivery staff may only update paid, delivered and lost.
     * Impresa, NFC and listo are written by print/NFC services.
     * Repuesto # is the count of printed reprint requests for that student and cycle.
     */
    public function rules(): array
    {
        return [
            'academic_year_id' => ['required', 'integer', 'exists:academic_years,id'],
            'paid' => ['sometimes', 'boolean'],
            'delivered' => ['sometimes', 'boolean'],
            'lost' => ['sometimes', 'boolean'],
        ];
    }
}
