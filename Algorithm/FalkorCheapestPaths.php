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
use Dpi\Graph\Support;
use Dpi\Graph\Traversal;

/**
 * The native FalkorDB algorithm (algo.SPpaths) for the single cheapest path
 * without a filter. $fallback searches in PHP otherwise.
 *
 * algo.SPpaths is safe only with pathCount 1: with more, the call hangs on
 * graphs of about 10k nodes and ignores the query timeout. When the cheapest
 * path does not fit the query hops, $fallback searches instead.
 */
final readonly class FalkorCheapestPaths implements Algorithm\CheapestPaths\CheapestPaths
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
        private Algorithm\CheapestPaths\CheapestPaths $fallback,
    ) {
    }

    /**
     * @throws Props\UnsupportedPropertyNameException
     *   when the weight, cost or a filter property name is not a plain
     *   identifier
     */
    public function find(Algorithm\CheapestPaths\CheapestPathsQuery $query): array
    {
        Falkor\FalkorAdapter::assertPropertyNameAllowed($query->weightProp);
        if (null !== $query->costCap) {
            Falkor\FalkorAdapter::assertPropertyNameAllowed($query->costCap->prop);
        }
        Falkor\FalkorAdapter::assertFilterAllowed($query->filter);
        if (1 !== $query->limit || null !== $query->filter) {
            return $this->fallback->find($query);
        }

        [$from, $to] = $this->ids->qualifiedList($query->from, $query->to);
        // algo.SPpaths rejects null options, so add costProp and maxCost only
        // when set.
        $params = ['from' => $from, 'to' => $to, 'weightProp' => $query->weightProp, 'pathCount' => 1];
        $extra = '';
        if (null !== $query->costCap) {
            $params += ['costProp' => $query->costCap->prop, 'maxCost' => $query->costCap->max];
            $extra = ', costProp: $costProp, maxCost: $maxCost';
        }

        $rows = ($this->query)(
            "MATCH (a:Node {_qualifiedId: \$from}), (b:Node {_qualifiedId: \$to})
             CALL algo.SPpaths({
                 sourceNode: a, targetNode: b, relTypes: ['EDGE'],
                 weightProp: \$weightProp, pathCount: \$pathCount{$extra}
             })
             YIELD path AS p, pathWeight, pathCost
             RETURN pathWeight AS weight, " . (null === $query->costCap ? '' : 'pathCost AS cost, ') . Adapter\Cypher\AbstractCypherAdapter::PATH_PROJECTION . '
             ORDER BY weight',
            $params,
        );
        if ([] !== $rows && count(Support\Value::maps($rows[0]['edgeProps'] ?? null)) > $query->maxHops) {
            return $this->fallback->find($query);
        }

        return array_map($this->toPath, $rows);
    }
}
