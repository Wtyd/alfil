<?php

declare(strict_types=1);

namespace Tests\Unit\Configuration;

use Tests\Utils\TestCase\UnitTestCase;
use Tests\Support\AssertWarningsTrait;
use Wtyd\Alfil\Configuration\FlowDependencyGraph;
use Wtyd\Alfil\Configuration\JobRef;
use Wtyd\Alfil\Configuration\ValidationResult;

/**
 * FEAT-3 · Group B — DAG validation (cycles, missing target, topo sort, descendants).
 *
 * The graph encapsulates static validation of the `needs` cross-job relations:
 * unknown targets, cycles of any length (n ≥ 1 including self-loop), duplicate
 * job declarations, and the topological order used by the executor.
 */
class FlowDependencyGraphTest extends UnitTestCase
{
    use AssertWarningsTrait;

    /** @test */
    public function B0_simple_dag_returns_stable_topological_order()
    {
        $refs = [
            $this->ref('yarn-install'),
            $this->ref('eslint', ['yarn-install']),
            $this->ref('phpstan'),
        ];

        $graph = $this->buildExpectNoErrors('qa', $refs);

        $this->assertSame(['yarn-install', 'eslint', 'phpstan'], $graph->getOrderedNames());
    }

    /** @test */
    public function B1_needs_referencing_undefined_job_returns_error()
    {
        $refs = [
            $this->ref('eslint', ['yarn-install']),  // yarn-install not declared
        ];
        $result = new ValidationResult();

        $graph = FlowDependencyGraph::build('qa', $refs, $result);

        $this->assertNull($graph);
        $this->assertErrorEquals(
            "Flow 'qa' job ref 'eslint': 'needs' references undefined job 'yarn-install'.",
            $result
        );
    }

    /** @test */
    public function B2_cycle_of_two_returns_error_with_chain()
    {
        // A → B → A
        $refs = [
            $this->ref('A', ['B']),
            $this->ref('B', ['A']),
        ];
        $result = new ValidationResult();

        $graph = FlowDependencyGraph::build('qa', $refs, $result);

        $this->assertNull($graph);
        $this->assertErrorEquals(
            "Flow 'qa': 'needs' has a cycle: A -> B -> A.",
            $result
        );
    }

    /**
     * @test
     * The DFS reaches the cycle through a job that is not part of it
     * (Z → A → B → A). The message names the cycle only, not the path that
     * led to it.
     */
    public function B2b_cycle_reached_through_a_lead_in_job_reports_only_the_cycle()
    {
        $refs = [
            $this->ref('Z', ['A']),
            $this->ref('A', ['B']),
            $this->ref('B', ['A']),
        ];
        $result = new ValidationResult();

        $graph = FlowDependencyGraph::build('qa', $refs, $result);

        $this->assertNull($graph);
        $this->assertErrorEquals(
            "Flow 'qa': 'needs' has a cycle: A -> B -> A.",
            $result
        );
    }

    /** @test */
    public function B3_cycle_of_three_returns_error_with_full_chain()
    {
        // A → B → C → A
        $refs = [
            $this->ref('A', ['C']),  // A needs C
            $this->ref('B', ['A']),  // B needs A
            $this->ref('C', ['B']),  // C needs B → cycle
        ];
        $result = new ValidationResult();

        $graph = FlowDependencyGraph::build('qa', $refs, $result);

        $this->assertNull($graph);
        $this->assertStringContainsString(
            "Flow 'qa': 'needs' has a cycle:",
            $result->getErrors()[0]
        );
        // The cycle text must include all three nodes
        foreach (['A', 'B', 'C'] as $node) {
            $this->assertStringContainsString($node, $result->getErrors()[0]);
        }
    }

    /** @test */
    public function B3b_self_loop_is_detected_as_cycle_of_length_one()
    {
        // A → A
        $refs = [
            $this->ref('A', ['A']),
        ];
        $result = new ValidationResult();

        $graph = FlowDependencyGraph::build('qa', $refs, $result);

        $this->assertNull($graph);
        $this->assertErrorEquals(
            "Flow 'qa': 'needs' has a cycle: A -> A.",
            $result
        );
    }

    /** @test */
    public function B4_valid_dag_without_cycles_returns_graph()
    {
        $refs = [
            $this->ref('yarn'),
            $this->ref('eslint', ['yarn']),
            $this->ref('prettier', ['yarn']),
            $this->ref('phpstan'),
        ];

        $graph = $this->buildExpectNoErrors('qa', $refs);

        $this->assertNotNull($graph);
    }

    /** @test */
    public function B5_duplicate_job_declaration_returns_error()
    {
        $refs = [
            $this->ref('eslint'),
            $this->ref('eslint', ['yarn']),
        ];
        $result = new ValidationResult();

        $graph = FlowDependencyGraph::build('qa', $refs, $result);

        $this->assertNull($graph);
        $this->assertErrorEquals(
            "Flow 'qa': job 'eslint' is declared more than once.",
            $result
        );
    }

    /**
     * @test
     * The duplicate alone rejects the flow. In B5 the second entry also needs a
     * job that is not in the flow, so the graph came back null either way.
     */
    public function B5b_duplicate_job_declaration_alone_rejects_the_flow()
    {
        $refs = [
            $this->ref('eslint'),
            $this->ref('phpcs'),
            $this->ref('eslint'),
        ];
        $result = new ValidationResult();

        $graph = FlowDependencyGraph::build('qa', $refs, $result);

        $this->assertSame(
            [null, ["Flow 'qa': job 'eslint' is declared more than once."]],
            [$graph, $result->getErrors()]
        );
    }

    /** @test */
    public function C1_topological_order_respects_dependencies()
    {
        $refs = [
            $this->ref('yarn'),
            $this->ref('eslint', ['yarn']),
            $this->ref('prettier', ['yarn']),
            $this->ref('phpstan'),
            $this->ref('phpcs'),
        ];

        $graph = $this->buildExpectNoErrors('qa', $refs);
        $order = $graph->getOrderedNames();

        // yarn must come before eslint/prettier
        $this->assertLessThan(array_search('eslint', $order, true), array_search('yarn', $order, true));
        $this->assertLessThan(array_search('prettier', $order, true), array_search('yarn', $order, true));
    }

    /** @test */
    public function C2_stable_sort_preserves_declaration_order_among_unrelated_nodes()
    {
        // No dependencies — order must equal declaration order
        $refs = [
            $this->ref('a'),
            $this->ref('b'),
            $this->ref('c'),
        ];

        $graph = $this->buildExpectNoErrors('qa', $refs);

        $this->assertSame(['a', 'b', 'c'], $graph->getOrderedNames());
    }

    /** @test */
    public function C3_no_needs_anywhere_preserves_declaration_order()
    {
        $refs = [
            $this->ref('phpstan'),
            $this->ref('phpcs'),
            $this->ref('phpmd'),
        ];

        $graph = $this->buildExpectNoErrors('qa', $refs);

        $this->assertSame(['phpstan', 'phpcs', 'phpmd'], $graph->getOrderedNames());
    }

    /** @test */
    public function descendantsOf_returns_transitive_dependents()
    {
        // yarn → eslint → lint-fix; phpstan independiente
        $refs = [
            $this->ref('yarn'),
            $this->ref('eslint', ['yarn']),
            $this->ref('lint-fix', ['eslint']),
            $this->ref('phpstan'),
        ];

        $graph = $this->buildExpectNoErrors('qa', $refs);

        $this->assertEqualsCanonicalizing(
            ['eslint', 'lint-fix'],
            $graph->descendantsOf('yarn')
        );
        $this->assertEqualsCanonicalizing(
            ['lint-fix'],
            $graph->descendantsOf('eslint')
        );
        $this->assertSame([], $graph->descendantsOf('phpstan'));
        $this->assertSame([], $graph->descendantsOf('lint-fix'));
    }

    /** @test */
    public function descendantsOf_unknown_job_returns_empty()
    {
        $refs = [$this->ref('a')];
        $graph = $this->buildExpectNoErrors('qa', $refs);

        $this->assertSame([], $graph->descendantsOf('nonexistent'));
    }

    /**
     * Pathogenic shape for the DFS dep loop (Infection Continue_→break at
     * FlowDependencyGraph:176): a node whose `needs` lists an ALREADY VISITED
     * dep BEFORE the dep that closes a cycle. With `break`, the deps after
     * the visited one are never examined and the cycle escapes to runtime
     * (deadlock class). Two-elements rule: [visited, cycling] in that order.
     *
     * @test
     */
    public function B6_cycle_behind_an_already_visited_dep_is_still_detected()
    {
        // V (no needs) is visited first; X needs [V, C]; C needs X → cycle X → C → X.
        $refs = [
            $this->ref('V'),
            $this->ref('X', ['V', 'C']),
            $this->ref('C', ['X']),
        ];
        $result = new ValidationResult();

        $graph = FlowDependencyGraph::build('qa', $refs, $result);

        $this->assertNull($graph);
        $this->assertErrorEquals(
            "Flow 'qa': 'needs' has a cycle: X -> C -> X.",
            $result
        );
    }

    /**
     * Same shape as B6 but one level up: the OUTER loop of `findCycle()`,
     * which walks every declared job and skips the ones a previous DFS
     * already explored. `break` there stops the whole scan at the first
     * already-visited entry, so any cycle declared behind it never gets
     * looked at — the DAG validates clean and the flow deadlocks at runtime.
     *
     * Needs two things at once: a job reached as a DEPENDENCY of an earlier
     * one (so it is already visited when its own turn comes) and a cycle
     * declared AFTER it.
     *
     * @test
     */
    public function B7_cycle_declared_after_an_already_explored_job_is_still_detected()
    {
        // A needs B, so B is already visited when the outer loop reaches it.
        // The C ↔ D cycle sits behind B in declaration order.
        $refs = [
            $this->ref('A', ['B']),
            $this->ref('B'),
            $this->ref('C', ['D']),
            $this->ref('D', ['C']),
        ];
        $result = new ValidationResult();

        $graph = FlowDependencyGraph::build('qa', $refs, $result);

        $this->assertNull($graph);
        $this->assertErrorEquals(
            "Flow 'qa': 'needs' has a cycle: C -> D -> C.",
            $result
        );
    }

    /**
     * Diamond WITH join (a node converging on 2 needs) — the fan-out shape
     * was covered but no node had multiple needs. Verifies the stable
     * topological order across the join.
     *
     * @test
     */
    public function C4_diamond_with_join_keeps_topological_order()
    {
        // build → {lint, unit} → package
        $refs = [
            $this->ref('package', ['lint', 'unit']),
            $this->ref('lint', ['build']),
            $this->ref('unit', ['build']),
            $this->ref('build'),
        ];
        $graph = $this->buildExpectNoErrors('qa', $refs);

        $this->assertSame(['build', 'lint', 'unit', 'package'], $graph->getOrderedNames());
    }

    /**
     * @param string[] $needs
     */
    private function ref(string $name, array $needs = []): JobRef
    {
        return new JobRef($name, null, null, $needs);
    }

    /**
     * @param JobRef[] $refs
     */
    private function buildExpectNoErrors(string $flowName, array $refs): FlowDependencyGraph
    {
        $result = new ValidationResult();
        $graph = FlowDependencyGraph::build($flowName, $refs, $result);

        $this->assertFalse(
            $result->hasErrors(),
            'Unexpected errors: ' . implode("\n", $result->getErrors())
        );
        $this->assertNotNull($graph);
        return $graph;
    }
}
