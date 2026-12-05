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

/**
 * Builds a FalkorAdapter from a DSN such as
 * falkordb://:password@host:6379/graph-name.
 *
 * When the DSN has no path, the graph is named "network".
 */
#[Adapter\Factory\AsGraphAdapter('FalkorDB', ['falkordb'], 'falkordb://:password@host:6379/graph-name', packages: ['falkordb/falkordb-php' => \FalkorDB\FalkorDB::class], extensions: ['redis'])]
final class FalkorAdapterFactory implements Adapter\Factory\GraphAdapterFactoryInterface
{
    public function create(Adapter\Factory\Dsn $dsn): FalkorAdapter
    {
        if ('' === $dsn->getHost()) {
            throw new \InvalidArgumentException('A FalkorDB DSN looks like falkordb://:password@host:6379/graph-name');
        }
        $password = $dsn->getPassword() ?? $dsn->getUser();

        // The client connects now. A failed connection throws, and phpredis
        // also raises a warning, which @ hides.
        $client = @\FalkorDB\FalkorDB::connect([
            'host' => $dsn->getHost(),
            'port' => $dsn->getPort(6379),
            'auth' => null === $password || '' === $password ? null : $password,
            // Reuses the socket across requests under FPM.
            'persistent' => true,
            // A backstop: the server stops queries first (below), except
            // algo.SPpaths.
            'readTimeout' => 5.0,
            // Otherwise falkordb-php v0.1.0 passes null, which phpredis 5.x
            // rejects.
            'context' => [],
        ]);

        return new FalkorAdapter($client, '' === ($graph = ltrim($dsn->getPath() ?? '', '/')) ? 'network' : $graph, timeoutMs: 4_000);
    }

    public function supports(Adapter\Factory\Dsn $dsn): bool
    {
        return 'falkordb' === $dsn->getScheme();
    }
}
