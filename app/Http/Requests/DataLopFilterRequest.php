<?php

namespace App\Http\Requests;

use App\Enums\LopStatus;
use App\Enums\ProgramType;
use App\Enums\UserRole;
use App\Models\QeLop;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class DataLopFilterRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->hasRole(...UserRole::adminLevel())
            && $this->user()->can('viewAny', QeLop::class);
    }

    public function rules(): array
    {
        return [
            'q' => ['nullable', 'string', 'max:255'],
            'program' => ['nullable', Rule::enum(ProgramType::class)],
            'status' => ['nullable', Rule::enum(LopStatus::class)],
            'branch' => ['nullable', 'string', 'max:255'],
            'service_area_name' => ['nullable', 'string', 'max:255'],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d', ...($this->filled('date_from') ? ['after_or_equal:date_from'] : [])],
            'page' => ['nullable', 'integer', 'min:1'],
        ];
    }

    public function messages(): array
    {
        return [
            'date_from.date_format' => 'Tanggal mulai Reported Date harus valid.',
            'date_to.date_format' => 'Tanggal akhir Reported Date harus valid.',
            'date_to.after_or_equal' => 'Tanggal akhir Reported Date tidak boleh sebelum tanggal mulai.',
        ];
    }

    public function attributes(): array
    {
        return ['q' => 'pencarian', 'program' => 'program', 'status' => 'status Dompis', 'branch' => 'branch', 'service_area_name' => 'nama Service Area', 'date_from' => 'tanggal mulai Reported Date', 'date_to' => 'tanggal akhir Reported Date'];
    }
}
