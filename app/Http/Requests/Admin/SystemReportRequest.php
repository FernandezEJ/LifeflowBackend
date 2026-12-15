<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class SystemReportRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $month = $this->input('month');
        if (is_string($month) && strlen($month) <= 2 && ctype_digit($month)) {
            $this->merge(['month' => (int) $month]);
        }
    }

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'year' => ['sometimes', 'integer', 'between:2000,'.(now('Asia/Manila')->year + 1)],
            'month' => ['sometimes', 'integer', 'between:1,12'],
            'blood_type' => ['sometimes', 'required', Rule::in(['A', 'A+', 'A-', 'B', 'B+', 'B-', 'AB', 'AB+', 'AB-', 'O', 'O+', 'O-'])],
            'event_id' => ['bail', 'sometimes', 'required', 'string', 'max:20', function (string $attribute, mixed $value, \Closure $fail): void {
                if ($value !== 'red-cross-dagupan' && (! ctype_digit($value) || (int) $value < 1
                    || ! DB::table('donation_opportunities')->where('id', $value)->exists())) {
                    $fail('Select a valid donation event.');
                }
            }],
        ];
    }
}
