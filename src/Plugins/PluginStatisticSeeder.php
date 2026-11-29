<?php

declare(strict_types=1);

namespace Polis\Plugins;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;
use Polis\Support\Statistic\MeasureDefinition;
use Polis\Support\Statistic\StatisticDefinition;
use RuntimeException;

/**
 * Seeds plugin-declared {@see PluginRegistrar::statistics()} specs into the host
 * application's `statistics` table, idempotently.
 *
 * Host-agnostic by construction: the Statistic (and optional StatisticFilter)
 * model classes are injected — the package base models resolve to the consumer's
 * `App\Models\Statistic\*` subclasses in a real app, while a test can point this
 * at any Eloquent model backed by the same table shape. No HSC/voting specifics
 * live here; this is the reusable hook.
 *
 * Seeding contract
 * ----------------
 *  - Base (`kind = count`) specs are upserted FIRST, keyed by `name`, so their
 *    ids are known before derived specs resolve.
 *  - Derived (`kind = derived`) specs are upserted next; each operand in
 *    `derived_definition.operands` is a BASE statistic NAME, resolved to its id
 *    (an already-numeric operand is passed through). The stored
 *    `derived_definition.operands` therefore holds ids, matching what
 *    {@see StatisticDefinition::derivedOperandIds()} expects.
 *  - A spec's `measure` is normalized to the host-native shape (`agg` key) that
 *    {@see MeasureDefinition::fromArray()} reads; both `aggregate` and `agg` are
 *    accepted on input.
 *  - `filters` are reconciled by replacing the statistic's existing filter rows
 *    (hard delete via the base query builder so soft-deletes don't accumulate).
 *
 * Idempotent: running `seed()` repeatedly upserts the same rows by name and never
 * duplicates. A no-op when the `statistics` table does not yet exist (e.g. a boot
 * before `migrate` has run).
 */
final class PluginStatisticSeeder
{
    /**
     * @param  class-string<Model>  $statisticModel  Eloquent model for the `statistics` table.
     * @param  class-string<Model>|null  $filterModel  Eloquent model for `statistic_filters`,
     *                                                 or null to skip filter seeding.
     */
    public function __construct(
        private readonly string $statisticModel,
        private readonly ?string $filterModel = null,
    ) {}

    /**
     * Seed every collected statistic spec. Base stats first, derived second.
     *
     * @param  array<int, array<string, mixed>>  $specs
     */
    public function seed(array $specs): void
    {
        if ($specs === [] || ! $this->tableExists()) {
            return;
        }

        [$base, $derived] = $this->partition($specs);

        // name => id, so derived operands can be resolved to base-stat ids.
        $names = [];

        foreach ($base as $spec) {
            $statistic = $this->upsertBase($spec);
            $names[(string) $statistic->getAttribute('name')] = (int) $statistic->getKey();
        }

        foreach ($derived as $spec) {
            $this->upsertDerived($spec, $names);
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $specs
     * @return array{0: array<int, array<string, mixed>>, 1: array<int, array<string, mixed>>}
     */
    private function partition(array $specs): array
    {
        $base = [];
        $derived = [];

        foreach ($specs as $spec) {
            $kind = (string) ($spec['kind'] ?? StatisticDefinition::KIND_COUNT);

            if ($kind === StatisticDefinition::KIND_DERIVED) {
                $derived[] = $spec;
            } else {
                $base[] = $spec;
            }
        }

        return [$base, $derived];
    }

    /**
     * @param  array<string, mixed>  $spec
     */
    private function upsertBase(array $spec): Model
    {
        $statistic = $this->upsert($spec['name'] ?? null, [
            'kind' => StatisticDefinition::KIND_COUNT,
            'model' => (string) ($spec['model'] ?? ''),
            'relation' => (string) ($spec['relation'] ?? ''),
            'dimensions' => $spec['dimensions'] ?? null,
            'measure' => $this->normalizeMeasure($spec['measure'] ?? null),
            'joins' => $spec['joins'] ?? null,
            'derived_definition' => null,
            'public' => (bool) ($spec['public'] ?? false),
        ]);

        $this->syncFilters($statistic, (array) ($spec['filters'] ?? []));

        return $statistic;
    }

    /**
     * @param  array<string, mixed>  $spec
     * @param  array<string, int>  $names
     */
    private function upsertDerived(array $spec, array $names): Model
    {
        $definition = (array) ($spec['derived_definition'] ?? []);

        $operands = array_map(
            fn ($operand): int => $this->resolveOperandId($operand, $names),
            array_values((array) ($definition['operands'] ?? [])),
        );

        $statistic = $this->upsert($spec['name'] ?? null, [
            'kind' => StatisticDefinition::KIND_DERIVED,
            'model' => (string) ($spec['model'] ?? ''),
            'relation' => (string) ($spec['relation'] ?? ''),
            'dimensions' => $spec['dimensions'] ?? null,
            'measure' => $this->normalizeMeasure($spec['measure'] ?? null),
            'joins' => $spec['joins'] ?? null,
            'derived_definition' => [
                'operation' => (string) ($definition['operation'] ?? ''),
                'operands' => $operands,
            ],
            'public' => (bool) ($spec['public'] ?? false),
        ]);

        $this->syncFilters($statistic, (array) ($spec['filters'] ?? []));

        return $statistic;
    }

    /**
     * Upsert one statistic row by name.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function upsert(mixed $name, array $attributes): Model
    {
        $name = (string) $name;

        if ($name === '') {
            throw new RuntimeException('A plugin statistic spec must declare a non-empty name.');
        }

        /** @var Model $model */
        $model = $this->statisticModel;

        return $model::query()->updateOrCreate(['name' => $name], $attributes);
    }

    /**
     * Normalize an input measure spec to the host-native `measure` json shape
     * ({agg, column?, target?}) that the aggregation engine reads. Accepts either
     * `aggregate` or `agg` as the aggregate key.
     *
     * @return array<string, mixed>|null
     */
    private function normalizeMeasure(mixed $measure): ?array
    {
        if (! is_array($measure) || $measure === []) {
            return null;
        }

        $out = [
            'agg' => (string) ($measure['aggregate'] ?? $measure['agg'] ?? MeasureDefinition::COUNT),
        ];

        if (isset($measure['column'])) {
            $out['column'] = (string) $measure['column'];
        }

        if (isset($measure['target'])) {
            $out['target'] = $measure['target'];
        }

        return $out;
    }

    /**
     * Resolve a derived operand reference to a statistic id. A name is looked up
     * in the just-seeded base stats first, then the table; an already-numeric
     * reference is passed through.
     *
     * @param  array<string, int>  $names
     */
    private function resolveOperandId(mixed $operand, array $names): int
    {
        if (is_int($operand) || (is_string($operand) && ctype_digit($operand))) {
            return (int) $operand;
        }

        $name = (string) $operand;

        if (isset($names[$name])) {
            return $names[$name];
        }

        /** @var Model $model */
        $model = $this->statisticModel;
        $existing = $model::query()->where('name', $name)->first();

        if ($existing !== null) {
            return (int) $existing->getKey();
        }

        throw new RuntimeException(
            "Derived statistic operand [{$name}] could not be resolved to a seeded statistic."
        );
    }

    /**
     * Replace a statistic's filter rows with the declared set. Existing rows are
     * HARD-deleted through the base query builder so a soft-deleting filter model
     * doesn't accumulate tombstones across re-seeds.
     *
     * @param  array<int, array<string, mixed>>  $filters
     */
    private function syncFilters(Model $statistic, array $filters): void
    {
        if ($this->filterModel === null) {
            return;
        }

        /** @var Model $filterModel */
        $filterModel = $this->filterModel;
        $instance = new $filterModel;

        $instance->getConnection()
            ->table($instance->getTable())
            ->where('statistic_id', $statistic->getKey())
            ->delete();

        foreach ($filters as $filter) {
            if (! is_array($filter)) {
                continue;
            }

            $filterModel::query()->create([
                'statistic_id' => $statistic->getKey(),
                'field' => (string) ($filter['field'] ?? ''),
                'operator' => (string) ($filter['operator'] ?? ''),
                'value' => $filter['value'] ?? null,
            ]);
        }
    }

    private function tableExists(): bool
    {
        /** @var Model $model */
        $model = $this->statisticModel;
        $instance = new $model;

        return Schema::connection($instance->getConnectionName())
            ->hasTable($instance->getTable());
    }
}
