<?php

namespace App\Http\Requests\Venues;

use App\Enums\TableStatus;
use App\Models\Table;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

/** PATCH /tables/{id}/status: free | serving | cleaning | reserved (docs/03 section 6). */
class SetTableStatusRequest extends FormRequest
{
    public function authorize(): bool
    {
        $table = $this->route('table');
        $target = TableStatus::tryFrom((string) $this->input('status'));

        // Waiters may only set `serving` (own tables) or `free` after cleaning; the Gate knows the details.
        return $table instanceof Table && Gate::allows('table.status', array_filter([$table, $target]));
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'status' => ['required', 'in:free,serving,cleaning,reserved'],
            'reason' => ['nullable', 'string', 'max:255'],
        ];
    }
}
