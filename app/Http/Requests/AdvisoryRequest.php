<?php

namespace App\Http\Requests;

use App\Advisories\InvalidVersionRange;
use App\Advisories\VersionRange;
use App\Enums\AdvisorySeverity;
use App\Enums\Ecosystem;
use App\Enums\Software;
use App\Models\Advisory;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * An advisory (SPEC §3.24, §11.10). `target` is what it applies to: a
 * package ecosystem, with `name`, or a piece of server software. A saved
 * advisory keeps its target. `affected` is a list of ranges, each with the
 * version that fixes it; empty rows are dropped.
 */
class AdvisoryRequest extends FormRequest
{
    /** Without a letter or suffix, which server software versions lose when read (§11.6). */
    private const SOFTWARE_VERSION = '/^\d+(\.\d+)*(-\d+)?$/';

    public function authorize(): bool
    {
        return $this->user()?->can('manage') === true;
    }

    protected function prepareForValidation(): void
    {
        $advisory = $this->advisory();
        $target = $advisory?->target() ?? (string) $this->input('target');
        $name = trim((string) ($advisory !== null ? $advisory->name : $this->input('name')));
        $affected = [];

        foreach ((array) $this->input('affected') as $row) {
            $range = trim((string) (is_array($row) ? $row['range'] ?? '' : ''));
            $fixed = ltrim(trim((string) (is_array($row) ? $row['fixed'] ?? '' : '')), 'vV');

            if ($range !== '' || $fixed !== '') {
                $affected[] = ['range' => $range, 'fixed' => $fixed === '' ? null : $fixed];
            }
        }

        $this->merge([
            'target' => $target,
            'name' => match (Ecosystem::tryFrom($target)) {
                Ecosystem::Composer => strtolower($name),
                Ecosystem::Npm => $name,
                null => null,
            },
            'affected' => $affected,
            ...array_map(
                fn (mixed $value): ?string => trim((string) $value) === '' ? null : trim((string) $value),
                ['identifier' => $this->input('identifier'), 'title' => $this->input('title'), 'url' => $this->input('url'), 'note' => $this->input('note')],
            ),
        ]);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $ecosystem = Ecosystem::tryFrom((string) $this->input('target'));

        return [
            'target' => ['required', Rule::in(array_column(self::targets(), 'value'))],
            'name' => $ecosystem === null ? ['nullable'] : ['required', 'string', 'max:214', "regex:{$ecosystem->namePattern()}"],
            'identifier' => [
                'nullable', 'string', 'max:50',
                Rule::unique('advisories', 'identifier')
                    ->where('ecosystem', $ecosystem?->value)
                    ->where('name', $this->input('name'))
                    ->where('software', $ecosystem === null ? $this->input('target') : null)
                    ->ignore($this->advisory()),
            ],
            'title' => ['required', 'string', 'max:255'],
            'url' => ['nullable', 'string', 'max:255', 'url:https,http'],
            'severity' => ['required', Rule::enum(AdvisorySeverity::class)],
            'affected' => ['required', 'array', 'min:1', 'max:20'],
            'affected.*.range' => ['bail', 'required', 'string', 'max:150', $this->range(...)],
            'affected.*.fixed' => ['bail', 'nullable', 'string', 'max:50', $this->fixed(...)],
            'note' => ['nullable', 'string', 'max:255'],
        ];
    }

    /**
     * What to store, with every range written the same way.
     *
     * @return array<string, mixed>
     */
    public function values(): array
    {
        $values = $this->validated();
        $ecosystem = Ecosystem::tryFrom((string) $values['target']);
        $compare = $this->comparison();

        return [
            ...collect($values)->only(['identifier', 'title', 'url', 'severity', 'note', 'name'])->all(),
            'ecosystem' => $ecosystem,
            'software' => $ecosystem === null ? $values['target'] : null,
            'affected' => array_map(fn (array $row): array => [
                'range' => (string) VersionRange::parse($row['range'], $compare),
                'fixed' => $row['fixed'],
            ], $values['affected']),
        ];
    }

    /**
     * What an advisory can apply to: package ecosystems, then server software.
     *
     * @return list<array{value: string, label: string, package: bool}>
     */
    public static function targets(): array
    {
        return [
            ...array_map(fn (Ecosystem $ecosystem): array => ['value' => $ecosystem->value, 'label' => "{$ecosystem->label()} package", 'package' => true], Ecosystem::cases()),
            ...array_values(array_map(
                fn (Software $software): array => ['value' => $software->value, 'label' => $software->label(), 'package' => false],
                array_filter(Software::cases(), fn (Software $software): bool => $software->hasMinimum()),
            )),
        ];
    }

    /**
     * @param  Closure(string): mixed  $fail
     */
    private function range(string $attribute, mixed $value, Closure $fail): void
    {
        try {
            VersionRange::parse((string) $value, $this->comparison());
        } catch (InvalidVersionRange $exception) {
            $fail($exception->getMessage());
        }
    }

    /**
     * A version, and not one its own range still calls affected.
     *
     * @param  Closure(string): mixed  $fail
     */
    private function fixed(string $attribute, mixed $value, Closure $fail): void
    {
        $compare = $this->comparison();
        $version = (string) $value;

        if ($compare($version, $version) === null) {
            $fail('Enter one version, e.g. 4.4.14.');

            return;
        }

        try {
            if (VersionRange::parse((string) $this->input(str_replace('.fixed', '.range', $attribute)), $compare)->contains($version)) {
                $fail("{$version} is still in the affected range.");
            }
        } catch (InvalidVersionRange) {
            // The range has its own message.
        }
    }

    /**
     * The target's comparison, refusing versions that server software would
     * silently shorten: OpenSSL 1.1.1w is read as 1.1.1.
     *
     * @return Closure(string, string): ?int
     */
    private function comparison(): Closure
    {
        $software = Software::tryFrom((string) $this->input('target'));
        $compare = Advisory::comparison($software);

        return $software === null
            ? $compare
            : fn (string $a, string $b): ?int => preg_match(self::SOFTWARE_VERSION, $a) === 1 && preg_match(self::SOFTWARE_VERSION, $b) === 1
                ? $compare($a, $b)
                : null;
    }

    private function advisory(): ?Advisory
    {
        $advisory = $this->route('advisory');

        return $advisory instanceof Advisory ? $advisory : null;
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'target.in' => 'Choose what the advisory applies to.',
            'name.required' => 'Enter the package the advisory is for.',
            'name.regex' => (string) Ecosystem::tryFrom((string) $this->input('target'))?->nameHint(),
            'identifier.unique' => 'This advisory is already listed for it; change that one instead.',
            'title.required' => 'Enter a short title.',
            'severity.required' => 'Choose how severe it is.',
            'affected.required' => 'Enter at least one range, e.g. >= 4.3.2, < 4.4.14.',
            'affected.max' => 'Enter at most 20 ranges.',
            'affected.*.range.required' => 'Enter the affected versions, e.g. >= 4.3.2, < 4.4.14.',
        ];
    }
}
