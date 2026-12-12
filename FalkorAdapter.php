<?php

/*
 * This file is part of dpi/graph-falkor-adapter.
 *
 * SPDX-License-Identifier: BSD-3-Clause
 * License text: https://spdx.org/licenses/BSD-3-Clause.html
 */

declare(strict_types=1);

namespace Dpi\Graph\Adapter\Bridge\Falkor;

use Dpi\Graph\Adapter;
use Dpi\Graph\Adapter\Bridge\Falkor;
use Dpi\Graph\Algorithm;
use Dpi\Graph\Filter;
use Dpi\Graph\Props;
use Dpi\Graph\Support;
use FalkorDB\FalkorDB;
use FalkorDB\Graph\Graph;
use FalkorDB\Graph\QueryResult;

/**
 * A GraphAdapterInterface backed by FalkorDB: the scalable option, with native
 * path algorithms.
 *
 * AbstractCypherAdapter contains all the queries. FalkorAdapter runs the
 * queries through falkordb-php, and uses the native FalkorDB algorithms where
 * those help.
 */
final class FalkorAdapter extends Adapter\Cypher\AbstractCypherAdapter
{
    /**
     * The pattern for a namespace: the characters a graph name may contain,
     * because the namespace forms the end of the graph name, <graph
     * name>__<namespace>.
     */
    private const NAMESPACE_PATTERN = '/^[A-Za-z0-9_.-]{1,64}$/';
    private const NAMESPACE_RULE = 'up to 64 letters, digits, "_", "." or "-"';

    /**
     * The pattern for a property name: a plain identifier.
     */
    private const PROPERTY_PATTERN = '/^[A-Za-z_][A-Za-z0-9_]*$/';

    private readonly Graph $graph;

    /**
     * @param int|null $timeoutMs
     *   the server-side time limit per query. Keep the limit below the client
     *   read timeout. A query that the client gives up on keeps running on the
     *   server, and locks the graph, so writes queue behind the query.
     */
    public function __construct(
        private readonly FalkorDB $client,
        private readonly string $graphName,
        private readonly ?int $timeoutMs = null,
        private readonly ?string $namespace = null,
    ) {
        $this->graph = $client->selectGraph(null === Adapter\Storage\GraphNamespace::check($namespace, self::NAMESPACE_PATTERN, self::NAMESPACE_RULE) ? $graphName : "{$graphName}__{$namespace}");
    }

    /**
     * Indexes the qualified id, which every query uses to find a node, and the
     * id property, for ad-hoc Cypher.
     *
     * Each index may already exist. A graph stored before nodes had qualified
     * ids is emptied (resetEarlierLayout()).
     */
    #[\Override]
    public function ensureSchema(): void
    {
        foreach ([
            'CREATE INDEX FOR (n:Node) ON (n._qualifiedId)',
            "CREATE INDEX FOR (n:Node) ON (n.{$this->idProperty()})",
            'CREATE INDEX FOR (s:SavedPath) ON (s.id)',
        ] as $cypher) {
            try {
                $this->send(fn () => $this->graph->query($cypher));
            } catch (\Throwable) {
                // The index already exists.
            }
        }
        $this->resetEarlierLayout();
    }

    /**
     * The id property is in the index statement of ensureSchema(), so it must
     * be a property name that FalkorDB accepts.
     *
     * @throws Props\UnsupportedPropertyNameException
     *   when the property is not a plain identifier
     */
    #[\Override]
    #[\NoDiscard]
    public function withIdProperty(?string $property): static
    {
        if (null !== $property) {
            self::assertPropertyNameAllowed($property);
        }

        return parent::withIdProperty($property);
    }

    /**
     * Checks that a property name is a plain identifier.
     *
     * @throws Props\UnsupportedPropertyNameException
     *   when the name is not a plain identifier
     */
    public static function assertPropertyNameAllowed(string $name): void
    {
        if (1 !== preg_match(self::PROPERTY_PATTERN, $name)) {
            throw new Props\UnsupportedPropertyNameException($name, self::class, 'the FalkorDB client does not escape map keys, so a name must be a plain identifier');
        }
    }

    /**
     * Checks every property name in a path filter.
     *
     * @throws Props\UnsupportedPropertyNameException
     *   when a name is not a plain identifier
     */
    public static function assertFilterAllowed(?Filter\PathFilter $filter): void
    {
        foreach ([...$filter->edges ?? [], ...$filter->nodes ?? []] as $condition) {
            self::assertPropertyNameAllowed($condition->prop);
        }
    }

    #[\Override]
    protected function assertPropertyName(string $name): void
    {
        self::assertPropertyNameAllowed($name);
    }

    #[\Override]
    public function reset(): void
    {
        $this->send(fn () => $this->graph->query('MATCH (n) DETACH DELETE n'));
    }

    /**
     * A namespace is a separate graph on the same server: <graph
     * name>__<namespace>.
     */
    #[\Override]
    #[\NoDiscard]
    public function withNamespace(?string $namespace): static
    {
        return new self(
            client: $this->client,
            graphName: $this->graphName,
            timeoutMs: $this->timeoutMs,
            namespace: $namespace,
        )
            |> $this->keepPropsFactory(...)
            |> $this->keepNodeFactory(...)
            |> $this->keepIdProperty(...);
    }

    #[\Override]
    public function acceptsNamespace(string $namespace): bool
    {
        return 1 === preg_match(self::NAMESPACE_PATTERN, $namespace);
    }

    /**
     * Lists the namespaces that have a graph on the server, named <graph
     * name>__<namespace>.
     */
    #[\Override]
    public function namespaces(): array
    {
        return Adapter\Storage\GraphNamespace::extract(
            array_map(strval(...), $this->send(fn (): array => $this->client->list())),
            '/^' . preg_quote($this->graphName, '/') . '__(.+)$/',
            self::NAMESPACE_PATTERN,
        );
    }

    #[\Override]
    public function drop(): void
    {
        // Deleting a graph that does not exist is an error, so check first.
        if (in_array($this->graph->name(), $this->send(fn (): array => $this->client->list()), true)) {
            $this->send(fn () => $this->graph->delete());
        }
    }

    /**
     * Counts edges without the labels of the ends, which FalkorDB answers from
     * the count of the edge type instead of following every edge.
     *
     * Every EDGE joins two Nodes, and a namespace is a separate graph, so the
     * count is the same.
     */
    #[\Override]
    public function counts(): Adapter\GraphCounts
    {
        return Adapter\GraphCounts::lazy(
            fn (): int => max(0, Support\Value::int($this->query('MATCH (n:Node) RETURN count(n) AS n')[0]['n'] ?? 0)),
            fn (): int => max(0, Support\Value::int($this->query('MATCH ()-[r:EDGE]->() RETURN count(r) AS n')[0]['n'] ?? 0)),
        );
    }

    #[\Override]
    protected function query(string $cypher, array $params = [], bool $write = false): array
    {
        self::assertKeys($params);
        $options = array_filter(['params' => $params, 'timeout' => $this->timeoutMs], static fn (mixed $v): bool => null !== $v && [] !== $v);
        $options = [] === $options ? null : $options;
        $result = $this->send(fn () => $write ? $this->graph->query($cypher, $options) : $this->graph->roQuery($cypher, $options));

        return array_values($result->data ?? []);
    }

    /**
     * The native FalkorDB shortestPath() and algo.SPpaths, where those help.
     */
    #[\Override]
    protected function algorithms(): Algorithm\Algorithms
    {
        [$defaults, $ids] = [$this->defaultAlgorithms(), $this->storageIds()];

        return parent::algorithms()
            ->with(Algorithm\FewestHops\FewestHops::class, new Falkor\Algorithm\FalkorFewestHops($this->query(...), $this->toPath(...), $ids, $defaults->fewestHops()))
            ->with(Algorithm\CheapestPaths\CheapestPaths::class, new Falkor\Algorithm\FalkorCheapestPaths($this->query(...), $this->toPath(...), $ids, $defaults->cheapestPaths()));
    }

    /**
     * Tests for a string with typeOf(), because FalkorDB evaluates both
     * branches of a CASE. typeOf() is safe on any value, but STARTS WITH on a
     * value that is not a string is an error.
     */
    #[\Override]
    protected function stringOrNull(string $property): string
    {
        return "CASE WHEN typeOf({$property}) = 'String' THEN {$property} END";
    }

    /**
     * Runs ad-hoc Cypher.
     *
     * raw() is not part of GraphAdapterInterface, so code that calls raw()
     * works only with FalkorDB.
     *
     * @param array<string,mixed> $params
     *
     * @throws Props\UnsupportedPropertyNameException
     *   when a map key in $params is not a plain identifier
     */
    public function raw(string $cypher, array $params = [], bool $readOnly = true): QueryResult
    {
        self::assertKeys($params);
        $options = [] === $params ? null : ['params' => $params];

        return $this->send(fn () => $readOnly ? $this->graph->roQuery($cypher, $options) : $this->graph->query($cypher, $options));
    }

    /**
     * Checks every map key in the parameters, at any depth, because the client
     * writes the keys into the query string as they are.
     *
     * @param array<mixed> $params
     *
     * @throws Props\UnsupportedPropertyNameException
     *   when a map key is not a plain identifier
     */
    private static function assertKeys(array $params): void
    {
        $isList = array_is_list($params);
        foreach ($params as $key => $value) {
            if (!$isList) {
                self::assertPropertyNameAllowed((string) $key);
            }
            if (is_array($value)) {
                self::assertKeys($value);
            }
        }
    }

    /**
     * Runs a command, and closes the connection when the command fails.
     *
     * After a client read timeout, the server reply is still on the way, and
     * phpredis keeps the socket open. Every later command would then read the
     * reply to the command before. Once the connection is closed, the next
     * command reconnects (persistent sockets included).
     *
     * @template T
     *
     * @param \Closure(): T $command
     *
     * @return T
     */
    private function send(\Closure $command): mixed
    {
        try {
            return $command();
        } catch (\Throwable $e) {
            $this->client->close();

            throw $e;
        }
    }
}
