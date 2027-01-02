<?php

namespace App\Services;

use App\Enums\UserRole;
use App\Models\Setting;
use App\Models\User;
use App\Services\Concerns\NormalizesAmounts;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * Values an administrator can change without touching the code; the defaults are in config/evaluation.php, config/membership.php, config/public_register.php and config/follow_up.php.
 */
class SettingsService
{
    public const int MAX_MEMBERSHIP_MONTHS = 24;

    use NormalizesAmounts;

    private const array OPTIONAL_KEYS = [
        'membership_fee',
        'membership_months',
        'association_name',
        'association_address',
        'signatory_name',
        'signatory_role',
        'attestation_wording',
        'register_is_open',
        'register_text',
        'alert_days',
    ];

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
     * Amount proposed for a new membership, or null when the association has not set one.
     */
    public function membershipFee(): ?string
    {
        $fee = $this->get('membership_fee', config('membership.fee'));

        return $fee === null ? null : number_format((float) $fee, 2, '.', '');
    }

    public function membershipMonths(): int
    {
        return (int) $this->get('membership_months', config('membership.months'));
    }

    /**
     * Who issues attestations, as printed on them.
     *
     * @return array{name: string, address: string|null, signatory_name: string|null, signatory_role: string|null, wording: string}
     */
    public function association(): array
    {
        $text = fn (string $key): ?string => filled($value = $this->get($key, config("membership.{$key}"))) ? (string) $value : null;

        return [
            'name' => (string) $text('association_name'),
            'address' => $text('association_address'),
            'signatory_name' => $text('signatory_name'),
            'signatory_role' => $text('signatory_role'),
            'wording' => (string) $text('attestation_wording'),
        ];
    }

    /**
     * Whether everything an attestation must print about the association is filled in.
     */
    public function canPrintAttestations(): bool
    {
        $association = $this->association();

        return $association['address'] !== null && $association['signatory_name'] !== null && $association['signatory_role'] !== null;
    }

    public function isPublicRegisterOpen(): bool
    {
        return (bool) $this->get('register_is_open', config('public_register.is_open'));
    }

    /**
     * Explanation shown under the public register.
     */
    public function publicRegisterText(): string
    {
        return (string) $this->get('register_text', config('public_register.text'));
    }

    /**
     * How many days before an end date the follow-up lists show it.
     */
    public function alertDays(): int
    {
        return (int) $this->get('alert_days', config('follow_up.alert_days'));
    }

    /**
     * Membership, attestation, register and alert values are only changed when given.
     *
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

        if (array_key_exists('membership_fee', $values)) {
            $values['membership_fee'] = filled($values['membership_fee']) ? self::normalizeAmount($values['membership_fee']) : null;
        }

        $validated = Validator::make($values, [
            'sla_days' => ['required', 'integer', 'min:1', 'max:365'],
            'total_tolerance' => ['required', 'numeric', 'decimal:0,4', 'min:0', 'max:1'],
            'criteria' => ['required', 'array', 'min:1'],
            'criteria.*.label' => ['required', 'string', 'max:255', 'distinct'],
            'criteria.*.is_required' => ['required', 'boolean'],
            'membership_fee' => ['sometimes', 'nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:99999999'],
            'membership_months' => ['sometimes', 'required', 'integer', 'min:1', 'max:'.self::MAX_MEMBERSHIP_MONTHS],
            'association_name' => ['sometimes', 'required', 'string', 'max:255'],
            'association_address' => ['sometimes', 'nullable', 'string', 'max:500'],
            'signatory_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'signatory_role' => ['sometimes', 'nullable', 'string', 'max:255'],
            'attestation_wording' => ['sometimes', 'required', 'string', 'max:3000'],
            'register_is_open' => ['sometimes', 'required', 'boolean'],
            'register_text' => ['sometimes', 'required', 'string', 'max:1000'],
            'alert_days' => ['sometimes', 'required', 'integer', 'min:1', 'max:365'],
        ])->validate();

        DB::transaction(function () use ($validated, $editor): void {
            $previousCriteria = $this->criteria();
            $gridVersion = $this->gridVersion();

            $this->put('sla_days', (int) $validated['sla_days'], $editor);
            $this->put('total_tolerance', (float) $validated['total_tolerance'], $editor);
            $this->put('criteria', array_values($validated['criteria']), $editor);

            foreach (self::OPTIONAL_KEYS as $key) {
                if (array_key_exists($key, $validated)) {
                    $this->put($key, $validated[$key], $editor);
                }
            }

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

    /**
     * An emptied value goes back to its default.
     */
    private function put(string $key, mixed $value, User $editor): void
    {
        if ($value === null) {
            Setting::query()->where('key', $key)->delete();

            return;
        }

        Setting::query()->updateOrCreate(['key' => $key], ['value' => $value, 'updated_by' => $editor->getKey()]);
    }
}
