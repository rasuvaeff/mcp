<?php

declare(strict_types=1);

namespace Rasuvaeff\Mcp\Tests\Interceptor;

use Rasuvaeff\Mcp\Interceptor\ToolCallBudgetInterceptor;
use Rasuvaeff\Mcp\Tests\Support\SessionBudget\BudgetHarness;
use Rasuvaeff\Mcp\Tests\Support\SessionBudget\BudgetModel;
use Rasuvaeff\Mcp\Tests\Support\SessionBudget\CallToolCommand;
use Rasuvaeff\Mcp\Tests\Support\SessionBudget\ReInitializeCommand;
use Rasuvaeff\Mcp\Tests\Support\StatelessBudget\AdvanceClockCommand;
use Rasuvaeff\Mcp\Tests\Support\StatelessBudget\StatelessBudgetHarness;
use Rasuvaeff\Mcp\Tests\Support\StatelessBudget\StatelessBudgetModel;
use Rasuvaeff\Mcp\Tests\Support\StatelessBudget\StatelessCallCommand;
use Rasuvaeff\PropertyTesting\ArbitraryInterface;
use Rasuvaeff\PropertyTesting\Classify;
use Rasuvaeff\PropertyTesting\Gen;
use Rasuvaeff\PropertyTesting\Property;
use Rasuvaeff\PropertyTesting\StateMachine\CommandSequence;
use Rasuvaeff\PropertyTesting\StateMachine\StateMachine;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Test;

/**
 * The budget is a lifecycle, not a function: what a call does depends on every
 * call before it in the session. The individual cases in
 * {@see ToolCallBudgetInterceptorTest} pin fixed sequences; this drives
 * generated ones — arbitrary interleavings of tool calls and re-initializes —
 * against a model of the documented behaviour.
 *
 * Sequential on purpose. The interceptor's counter is a plain
 * read-modify-write over the SDK's lock-free `SessionInterface` and is
 * explicitly NOT concurrency-safe (see the class docblock and the package
 * AGENTS.md); a concurrent model would fail by design instead of finding a bug.
 */
#[Test]
#[Covers(ToolCallBudgetInterceptor::class)]
final class ToolCallBudgetStatefulPropertyTest
{
    #[Property(runs: 200, timeoutMs: 2000)]
    public function callsAreAllowedExactlyWhileTheSessionBudgetLasts(CommandSequence $sequence): void
    {
        [$budget, $calls, $resets] = $this->checkSessionBudget($sequence);

        Classify::cover($calls > $budget, 'sequence outruns the budget', 25.0);
        Classify::cover($resets > 0, 'sequence re-initializes', 25.0);
        Classify::when($resets > 0 && $calls > $budget, 'exhausted, then reset');
    }

    /**
     * @return array<string, ArbitraryInterface>
     */
    public static function callsAreAllowedExactlyWhileTheSessionBudgetLastsGenerators(): array
    {
        return ['sequence' => self::sessionSequence(swarm: false)];
    }

    /**
     * The session model under swarm testing: a sequence may lack calls or
     * re-initializations altogether. Kept apart from the property above, whose
     * coverage gates are calibrated against the uniform mix.
     */
    #[Property(runs: 200, timeoutMs: 2000)]
    public function sessionBudgetHoldsWhenSomeCommandsNeverHappen(CommandSequence $sequence): void
    {
        [, $calls, $resets] = $this->checkSessionBudget($sequence);

        // measured ~46% (16% without the swarm); gate at 30 leaves >4 sigma at 200 runs
        Classify::cover($resets === 0, 'never re-initializes', 30.0);
        Classify::when($calls === 0, 'never calls');
    }

    /**
     * @return array<string, ArbitraryInterface>
     */
    public static function sessionBudgetHoldsWhenSomeCommandsNeverHappenGenerators(): array
    {
        return ['sequence' => self::sessionSequence(swarm: true)];
    }

    /**
     * The stateless era: no session survives between calls, so the budget
     * lives per client and window. Interleaves three callers (one anonymous)
     * with clock advances that may cross window boundaries — the only thing
     * that resets a budget there.
     */
    #[Property(runs: 200, timeoutMs: 2000)]
    public function statelessCallsAreAllowedExactlyWhileTheClientWindowBudgetLasts(CommandSequence $sequence): void
    {
        [$rejected, $crossed] = $this->checkStatelessBudget($sequence);

        Classify::cover($rejected > 0, 'a call is rejected', 20.0);
        Classify::cover($crossed > 0, 'a window boundary is crossed', 20.0);
        Classify::when($rejected > 0 && $crossed > 0, 'rejected, then a new window');
    }

    /**
     * @return array<string, ArbitraryInterface>
     */
    public static function statelessCallsAreAllowedExactlyWhileTheClientWindowBudgetLastsGenerators(): array
    {
        return ['sequence' => self::statelessSequence(swarm: false)];
    }

    /**
     * The stateless model under swarm testing: histories where the clock never
     * moves, or where only some callers (the anonymous one included) ever call,
     * stop being rare.
     */
    #[Property(runs: 300, timeoutMs: 2000)]
    public function statelessBudgetHoldsWhenSomeCommandsNeverHappen(CommandSequence $sequence): void
    {
        [$rejected] = $this->checkStatelessBudget($sequence);

        $advances = \count(array_filter($sequence->commands, static fn(object $command): bool => $command instanceof AdvanceClockCommand));
        $calls = \count($sequence->commands) - $advances;

        // measured ~35%; gate at 22 leaves >4 sigma at 300 runs
        Classify::cover($advances === 0 && $rejected > 0, 'rejected, clock never moves', 22.0);
        Classify::when($calls === 0, 'never calls');
    }

    /**
     * @return array<string, ArbitraryInterface>
     */
    public static function statelessBudgetHoldsWhenSomeCommandsNeverHappenGenerators(): array
    {
        return ['sequence' => self::statelessSequence(swarm: true)];
    }

    /**
     * @param bool $swarm each sequence uses a random non-empty subset of the
     *        commands; the sequence may then be empty
     */
    public static function sessionSequence(bool $swarm): ArbitraryInterface
    {
        return Gen::flatMap(
            Gen::intBetween(1, 4),
            // a small budget on purpose: exhaustion has to be reachable
            // within a sequence short enough to shrink into something
            // readable
            static function (int $budget) use ($swarm): ArbitraryInterface {
                $sequence = Gen::commands(
                    new BudgetModel($budget),
                    [
                        Gen::constant(new CallToolCommand()),
                        Gen::constant(new CallToolCommand()),
                        Gen::constant(new ReInitializeCommand()),
                    ],
                    minLength: $swarm ? 0 : 1,
                    maxLength: 12,
                );

                return $swarm ? Gen::swarm($sequence) : $sequence;
            },
        );
    }

    /**
     * @param bool $swarm each sequence uses a random non-empty subset of the
     *        commands; the sequence may then be empty
     */
    public static function statelessSequence(bool $swarm): ArbitraryInterface
    {
        return Gen::flatMap(
            Gen::tuple(Gen::intBetween(1, 3), Gen::intBetween(5, 20)),
            static function (array $config) use ($swarm): ArbitraryInterface {
                $sequence = Gen::commands(
                    new StatelessBudgetModel(budget: $config[0], window: $config[1]),
                    [
                        Gen::constant(new StatelessCallCommand('alice')),
                        Gen::constant(new StatelessCallCommand('alice')),
                        Gen::constant(new StatelessCallCommand('bob')),
                        Gen::constant(new StatelessCallCommand(null)),
                        Gen::map(Gen::intBetween(1, 15), static fn(int $seconds): AdvanceClockCommand => new AdvanceClockCommand($seconds)),
                    ],
                    minLength: $swarm ? 0 : 1,
                    maxLength: 16,
                );

                return $swarm ? Gen::swarm($sequence) : $sequence;
            },
        );
    }

    /**
     * Runs the session sequence and checks the aggregate the operator cares
     * about — how many tool calls the whole run let through.
     *
     * @return array{int, int, int} budget, calls, resets
     */
    private function checkSessionBudget(CommandSequence $sequence): array
    {
        $initial = $sequence->initialModel;
        $budget = $initial instanceof BudgetModel ? $initial->budget : 1;

        $calls = 0;
        $resets = 0;
        $usedInSession = 0;
        $expectedExecuted = 0;

        foreach ($sequence->commands as $command) {
            if ($command instanceof ReInitializeCommand) {
                $resets++;
                $usedInSession = 0;

                continue;
            }

            $calls++;

            if ($usedInSession < $budget) {
                $usedInSession++;
                $expectedExecuted++;
            }
        }

        $harness = new BudgetHarness($budget);

        StateMachine::check($sequence, static fn(): BudgetHarness => $harness);

        Assert::same($harness->executed, $expectedExecuted);

        return [$budget, $calls, $resets];
    }

    /**
     * @return array{int, int} rejected calls, window boundaries crossed
     */
    private function checkStatelessBudget(CommandSequence $sequence): array
    {
        $initial = $sequence->initialModel;
        $budget = $initial instanceof StatelessBudgetModel ? $initial->budget : 1;
        $window = $initial instanceof StatelessBudgetModel ? $initial->window : 1;

        $model = $initial instanceof StatelessBudgetModel ? $initial : new StatelessBudgetModel(1, 1);
        $rejected = 0;
        $crossed = 0;

        foreach ($sequence->commands as $command) {
            $before = $model;
            /** @var StatelessBudgetModel $model */
            $model = $command->nextState($model);

            if ($command instanceof StatelessCallCommand && $model === $before) {
                $rejected++;
            }

            if (intdiv($model->now, $window) !== intdiv($before->now, $window)) {
                $crossed++;
            }
        }

        $harness = new StatelessBudgetHarness($budget, $window);

        StateMachine::check($sequence, static fn(): StatelessBudgetHarness => $harness);

        Assert::same($harness->executed, $model->executed);

        return [$rejected, $crossed];
    }
}
