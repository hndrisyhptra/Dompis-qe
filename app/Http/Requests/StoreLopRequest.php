<?php

namespace App\Http\Requests;

use App\Enums\LopBudgetType;
use App\Enums\LopSegment;
use App\Enums\ProgramType;
use App\Models\Branch;
use App\Models\QeLop;
use App\Models\ServiceArea;
use App\Services\IhldIdConflictService;
use App\Services\IncidentTicketValidationService;
use App\Services\LopVisibilityService;
use App\Support\DatekRules;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreLopRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', QeLop::class) ?? false;
    }

    public function rules(): array
    {
        $rules = [
            'incident' => ['nullable', 'string', 'max:100', Rule::unique('qe_lops', 'incident')->withoutTrashed()],
            'nama_lop' => ['nullable', 'string', 'max:255'],
            'program_type' => ['required', Rule::enum(ProgramType::class)],
            'sto' => ['required', 'string', 'max:20', Rule::exists('service_areas', 'workzone')],
            'branch' => ['required', 'string', 'max:100', Rule::exists('branches', 'name')],
            'area' => ['required', 'string', 'max:10', Rule::exists('areas', 'code')],
            'segment' => ['required', 'array', 'min:1', 'max:'.LopSegment::MAX_SELECTIONS],
            'segment.*' => ['required', 'string', Rule::enum(LopSegment::class)],
            'budget_type' => [
                'nullable',
                'required',
                Rule::enum(LopBudgetType::class),
            ],
            'job_description' => ['required', 'string', 'max:2000'],
            'ticket_summary' => ['nullable', 'string', 'max:5000'],
            'ihld_id' => ['nullable', 'string', 'max:100'],
            'insera_files' => ['nullable', 'array', 'max:12'],
            'insera_files.*' => ['file', 'mimes:jpg,jpeg,png,webp', 'max:10240'],
            ...DatekRules::rules(),
        ];

        return $rules;
    }

    public function messages(): array
    {
        return [
            'segment.max' => 'Maksimal 5 segmen untuk setiap program.',
            'segment.min' => 'Pilih minimal 1 segmen.',
            'sto.exists' => 'STO tidak ditemukan di Master Service Area.',
            'branch.exists' => 'Branch tidak ditemukan.',
            'area.exists' => 'Area tidak ditemukan.',
            'insera_files.max' => 'Maksimal 12 file Capture Ticket Insera dalam satu kali input.',
            'insera_files.*.mimes' => 'Capture Ticket Insera harus berupa gambar JPG, PNG, atau WEBP.',
            'insera_files.*.max' => 'Ukuran setiap file Capture Ticket Insera maksimal 10 MB.',
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($v) {
            if ($this->filled('ihld_id') && ! $v->errors()->has('ihld_id')) {
                $check = app(IhldIdConflictService::class)->inspect($this->user(), (string) $this->input('ihld_id'));
                if (! $check['available']) {
                    $v->errors()->add('ihld_id', $check['message']);
                }
            }

            $area = trim((string) $this->input('area'));
            $branchName = trim((string) $this->input('branch'));
            $sto = mb_strtoupper(trim((string) $this->input('sto')));

            if ($area === '' || $branchName === '' || $sto === '') {
                return;
            }

            // Branch harus masuk ke Area terpilih
            $branch = Branch::with('regionRef.area')->where('name', $branchName)->first();
            if ($branch && $branch->regionRef && $branch->regionRef->area) {
                if ((string) $branch->regionRef->area->code !== (string) $area) {
                    $v->errors()->add('branch', 'Branch tidak termasuk dalam Area terpilih.');
                }
            }

            // STO harus masuk ke Branch terpilih
            $sa = ServiceArea::where('workzone', $sto)->first();
            if ($sa && $sa->branch && $sa->branch->name !== $branchName) {
                $v->errors()->add('sto', 'STO tidak termasuk dalam Branch terpilih.');
            }

            if ($branch && $sa && ! app(LopVisibilityService::class)->canUseLocation($this->user(), $branch->id_branch, $sa->id_service_area)) {
                $v->errors()->add('sto', 'Service Area berada di luar scope admin Anda.');
            }

            if ($v->errors()->isEmpty()) {
                $validation = app(IncidentTicketValidationService::class)->inspect(
                    (string) $this->input('incident'), ProgramType::from($this->input('program_type')),
                );
                if (! $validation['valid']) {
                    $v->errors()->add('incident', $validation['message']);
                }
            }
        });
    }

    protected function prepareForValidation(): void
    {
        $program = $this->input('program_type');
        $segmentNormalized = LopSegment::normalizeInput($this->input('segment'));

        $this->merge([
            'incident' => mb_strtoupper(trim((string) $this->input('incident'))),
            'sto' => mb_strtoupper(trim((string) $this->input('sto'))),
            'branch' => trim((string) $this->input('branch')),
            'area' => trim((string) $this->input('area')),
            'segment' => $segmentNormalized,
            'budget_type' => ProgramType::tryFrom((string) $program)?->budgetType()->value,
            'ihld_id' => filled($this->input('ihld_id'))
                ? trim((string) $this->input('ihld_id'))
                : null,
            'datek' => DatekRules::decode($this->input('datek')),
        ]);
    }
}
