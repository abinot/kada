<?php

namespace App\Http\Resources\Api\V1;

use App\Models\Record;
use App\Models\RecordValue;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Record */
class RecordResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'uuid' => $this->uuid,
            'title' => $this->title,
            'note' => $this->note,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
            'rows' => $this->values->sortBy([['sort_order', 'asc'], ['id', 'asc']])->values()
                ->map(fn (RecordValue $value): array => [
                    'id' => $value->id,
                    'parent_id' => $value->parent_id,
                    'key' => $value->key,
                    'type' => $value->value_type,
                    'value' => $value->formValue(),
                    ...($value->value_type === 'formula' ? ['result' => $value->typedValue()] : []),
                ]),
        ];
    }
}
