<?php

/*
 * This file is part of dpi/graph-falkor-adapter.
 *
 * SPDX-License-Identifier: BSD-3-Clause
 * License text: https://spdx.org/licenses/BSD-3-Clause.html
 */

declare(strict_types=1);

namespace Dpi\Graph\Adapter\Bridge\Falkor\Algorithm;

use Dpi\Graph\Adapter;
use Dpi\Graph\Adapter\Bridge\Falkor;
use Dpi\Graph\Algorithm;
use Dpi\Graph\Props;
use Dpi\Graph\Traversal;

/**
 * The native FalkorDB shortestPath() for a search without a filter between two
 * different nodes. $fallback searches in PHP otherwise.
 */
final readonly class FalkorFewestHops implements Algorithm\FewestHops\FewestHops
{
    /**
     * @param \Closure(string, array<string,mixed>): list<array<string,mixed>> $query
     *   AbstractCypherAdapter::query()
     * @param \Closure(array<string,mixed>): Traversal\Path $toPath
     *   AbstractCypherAdapter::toPath()
     */
    public function __construct(
        private \Closure $query,
        private \Closure $toPath,
        private Adapter\Storage\StorageIds $ids,
        private Algorithm\FewestHops\FewestHops $fallback,
    ) {
    }

    /**
     * @throws Props\UnsupportedPropertyNameException
     *   when a property name in the filter is not a plain identifier
     */
    public function find(Algorithm\FewestHops\FewestHopsQuery $query): ?Traversal\Path
    {
        Falkor\FalkorAdapter::assertFilterAllowed($query->filter);
        [$from, $to] = $this->ids->qualifiedList($query->from, $query->to);
        // A shortest-path search needs two different ends.
        if (null !== $query->filter || $from === $to) {
            return $this->fallback->find($query);
        }

        $rows = ($this->query)(
            "MATCH (a:Node {_qualifiedId: \$from}), (b:Node {_qualifiedId: \$to})
             WITH shortestPath((a)-[:EDGE*1..{$query->maxHops}]->(b)) AS p
             WHERE p IS NOT NULL
             RETURN " . Adapter\Cypher\AbstractCypherAdapter::PATH_PROJECTION,
            ['from' => $from, 'to' => $to],
        );

        return isset($rows[0]) ? ($this->toPath)($rows[0]) : null;
    }
}
