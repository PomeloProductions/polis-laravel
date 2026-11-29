<?php

declare(strict_types=1);

namespace Polis\Tests\Unit\Plugins;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Polis\Plugins\PluginContract;
use Polis\Plugins\PluginManager;
use Polis\Plugins\PluginRegistrar;
use Polis\Support\Statistic\StatisticDefinition;
use Polis\Tests\TestCase;

/**
 * Host-agnostic Statistic model for the seeding hook. Backed by the same
 * `statistics` table shape the package migrations build; stands in for the
 * consumer's App\Models\Statistic\Statistic in the standalone Unit suite.
 */
class SeededStatistic extends Model
{
    protected $table = 'statistics';

    protected $guarded = [];

    protected $casts = [
        'public' => 'boolean',
        'dimensions' => 'array',
        'joins' => 'array',
        'measure' => 'array',
        'derived_definition' => 'array',
    ];
}

class SeededStatisticFilter extends Model
{
    protected $table = 'statistic_filters';

    protected $guarded = [];
}

/**
 * A dummy plugin declaring two base statistics (one count, one sum) and a
 * derived ratio statistic that references the two base stats BY NAME.
 */
final class StatisticSeedingPlugin implements PluginContract
{
    public function key(): string
    {
        return 'stat-seeding';
    }

    public function name(): string
    {
        return 'Statistic Seeding Plugin';
    }

    public function version(): string
    {
        return '1.0.0';
    }

    public function capabilities(): array
    {
        return ['statistics'];
    }

    public function register(PluginRegistrar $registrar): void
    {
        $registrar->statistics([
            [
                'name' => 'Plays',
                'kind' => 'count',
                'model' => 'play',
                'relation' => 'plays',
                'measure' => ['aggregate' => 'count'],
                'filters' => [
                    ['field' => 'status', 'operator' => '=', 'value' => 'played'],
                ],
            ],
            [
                'name' => 'Total Score',
                'kind' => 'count',
                'model' => 'play',
                'relation' => 'plays',
                'measure' => ['aggregate' => 'sum', 'column' => 'score'],
            ],
            [
                'name' => 'Average Score',
                'kind' => 'derived',
                'derived_definition' => [
                    'operation' => 'ratio',
                    'operands' => ['Total Score', 'Plays'],
                ],
            ],
        ]);
    }
}

final class PluginStatisticSeedingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'plugins.enabled' => [StatisticSeedingPlugin::class],
            'plugins.statistics.model' => SeededStatistic::class,
            'plugins.statistics.filter_model' => SeededStatisticFilter::class,
        ]);

        $this->createStatisticsSchema();
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('statistic_filters');
        Schema::dropIfExists('statistics');
        parent::tearDown();
    }

    private function createStatisticsSchema(): void
    {
        Schema::create('statistics', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('kind')->default('count');
            $table->string('model');
            $table->string('relation');
            $table->json('dimensions')->nullable();
            $table->json('measure')->nullable();
            $table->json('joins')->nullable();
            $table->json('derived_definition')->nullable();
            $table->boolean('public')->default(false);
            $table->string('owner_type')->nullable();
            $table->unsignedBigInteger('owner_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('statistic_filters', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('statistic_id');
            $table->string('field');
            $table->string('operator');
            $table->string('value')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    private function manager(): PluginManager
    {
        return new PluginManager($this->app);
    }

    public function test_seeds_base_and_derived_statistics_with_resolved_operands(): void
    {
        $this->manager()->applyStatistics();

        $this->assertSame(3, SeededStatistic::query()->count());

        $plays = SeededStatistic::query()->where('name', 'Plays')->firstOrFail();
        $this->assertSame(StatisticDefinition::KIND_COUNT, $plays->kind);
        $this->assertSame(['agg' => 'count'], $plays->measure);
        $this->assertNull($plays->derived_definition);

        $totalScore = SeededStatistic::query()->where('name', 'Total Score')->firstOrFail();
        $this->assertSame(StatisticDefinition::KIND_COUNT, $totalScore->kind);
        $this->assertSame(['agg' => 'sum', 'column' => 'score'], $totalScore->measure);

        $derived = SeededStatistic::query()->where('name', 'Average Score')->firstOrFail();
        $this->assertSame(StatisticDefinition::KIND_DERIVED, $derived->kind);
        $this->assertSame('ratio', $derived->derived_definition['operation']);

        // Operands were declared by NAME and must resolve to the base stats' ids,
        // in operand order (numerator, denominator).
        $this->assertSame(
            [(int) $totalScore->id, (int) $plays->id],
            $derived->derived_definition['operands'],
        );

        // The parsed definition exposes the resolved ids to the derived engine.
        $definition = StatisticDefinition::for($derived);
        $this->assertTrue($definition->isDerived());
        $this->assertSame(
            [(int) $totalScore->id, (int) $plays->id],
            $definition->derivedOperandIds(),
        );

        // Declared filter was seeded against the base statistic.
        $this->assertSame(1, SeededStatisticFilter::query()->where('statistic_id', $plays->id)->count());
    }

    public function test_applying_twice_is_idempotent_and_does_not_duplicate(): void
    {
        $manager = $this->manager();

        $manager->applyStatistics();
        $firstIds = SeededStatistic::query()->orderBy('name')->pluck('id', 'name')->all();

        // A fresh manager re-discovers and re-applies; nothing should duplicate.
        $this->manager()->applyStatistics();

        $this->assertSame(3, SeededStatistic::query()->count());
        $secondIds = SeededStatistic::query()->orderBy('name')->pluck('id', 'name')->all();
        $this->assertSame($firstIds, $secondIds);

        // Filters are reconciled (replaced), not accumulated.
        $playsId = $firstIds['Plays'];
        $this->assertSame(1, SeededStatisticFilter::query()->where('statistic_id', $playsId)->count());

        // The derived operands still resolve to the same (unchanged) base ids.
        $derived = SeededStatistic::query()->where('name', 'Average Score')->firstOrFail();
        $this->assertSame(
            [$firstIds['Total Score'], $firstIds['Plays']],
            $derived->derived_definition['operands'],
        );
    }

    public function test_no_statistic_specs_is_a_clean_no_op(): void
    {
        config(['plugins.enabled' => []]);

        $this->manager()->applyStatistics();

        $this->assertSame(0, SeededStatistic::query()->count());
    }
}
