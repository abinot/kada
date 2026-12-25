<?php

namespace App\Http\Requests\Api\V1;

use App\Services\RecordFields;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class WriteRecordRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        $project = $this->route('project');
        $record = $this->route('record');

        return $record ? $this->user()->can('updateRecord', [$project, $record])
            : $this->user()->can('createRecord', $project);
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'title' => [$this->isMethod('post') ? 'required_without:rows' : 'sometimes', 'nullable', 'string', 'max:255'],
            'note' => ['sometimes', 'nullable', 'string', 'max:15000'],
            'rows' => ['sometimes', 'array', 'list', 'max:250'],
            'rows.*' => ['array:id,key,type,value,parent_id,result'],
            'rows.*.id' => ['sometimes', 'integer', 'min:1', 'distinct'],
            'rows.*.key' => ['required', 'string', 'max:100'],
            'rows.*.type' => ['required', 'string', Rule::in(array_keys(RecordFields::TYPES))],
            'rows.*.value' => ['present', function (string $attribute, mixed $value, \Closure $fail): void {
                $type = $this->input(str_replace('.value', '.type', $attribute));
                if ($value !== null && (! is_scalar($value) || ($type === 'string' && mb_strlen((string) $value) > 255))) {
                    $fail('مقدار با نوع فیلد سازگار نیست.');
                }
            }],
            'rows.*.parent_id' => ['sometimes', 'nullable', 'integer'],
        ];
    }
}
