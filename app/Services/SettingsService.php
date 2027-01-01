<?php

namespace App\Services;

use App\Enums\UserRole;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * Values an administrator can change without touching the code; config/evaluation.php holds the defaults.
 */
class SettingsService
{
    public static function canManage(?User $user): bool
    {
        return $user !== null && $user->is_active && $user->role === UserRole::Admin;
    }

    public function slaDays(): int
    {
        return (int) $this->get('sla_days', config('evaluation.sla_days'));
    }

    /**
     * Accepted gap between a formula total and 100, in percentage points.
     */
    public function totalTolerance(): float
    {
        return (float) $this->get('total_tolerance', config('evaluation.total_tolerance'));
    }

    /**
     * @return list<array{label: string, is_required: bool}>
     */
    public function criteria(): array
    {
        return array_values(array_map(
            fn (array $criterion): array => [
                'label' => (string) $criterion['label'],
                'is_required' => (bool) $criterion['is_required'],
            ],
            (array) $this->get('criteria', config('evaluation.criteria')),
        ));
    }

    public function gridVersion(): int
    {
        return (int) $this->get('grid_version', 1);
    }

    /**
     * @param  array<string, mixed>  $values
     */
    public function update(array $values, User $editor): void
    {
        if (! self::canManage($editor)) {
            throw new AuthorizationException;
        }

        if (is_string($values['total_tolerance'] ?? null)) {
            $values['total_tolerance'] = str_replace(',', '.', $values['total_tolerance']);
        }

        $validated = Validator::make($values, [
            'sla_days' => ['required', 'integer', 'min:1', 'max:365'],
            'total_tolerance' => ['required', 'numeric', 'decimal:0,4', 'min:0', 'max:1'],
            'criteria' => ['required', 'array', 'min:1'],
            'criteria.*.label' => ['required', 'string', 'max:255', 'distinct'],
            'criteria.*.is_required' => ['required', 'boolean'],
        ])->validate();

        DB::transaction(function () use ($validated, $editor): void {
            $previousCriteria = $this->criteria();
            $gridVersion = $this->gridVersion();

            $this->put('sla_days', (int) $validated['sla_days'], $editor);
            $this->put('total_tolerance', (float) $validated['total_tolerance'], $editor);
            $this->put('criteria', array_values($validated['criteria']), $editor);

            if ($this->criteria() !== $previousCriteria) {
                $this->put('grid_version', $gridVersion + 1, $editor);
            }
        });
    }

    private function get(string $key, mixed $default): mixed
    {
        $setting = Setting::query()->where('key', $key)->first();

        return $setting === null ? $default : $setting->value;
    }

    private function put(string $key, mixed $value, User $editor): void
    {
        Setting::query()->updateOrCreate(['key' => $key], ['value' => $value, 'updated_by' => $editor->getKey()]);
    }
}
