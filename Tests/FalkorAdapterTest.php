<?php

/*
 * This file is part of dpi/graph-falkor-adapter.
 *
 * SPDX-License-Identifier: BSD-3-Clause
 * License text: https://spdx.org/licenses/BSD-3-Clause.html
 */

declare(strict_types=1);

namespace Dpi\Graph\Adapter\Bridge\Falkor\Tests;

use Dpi\Graph\Adapter;
use Dpi\Graph\Adapter\Bridge\Falkor;
use Dpi\Graph\Tests;
use FalkorDB\FalkorDB;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;

/**
 * Runs the contract against the FalkorDB at FALKORDB_TEST_HOST, in a namespace
 * of the graph FALKORDB_TEST_GRAPH (default "contract_test").
 *
 * Skipped without phpredis, which falkordb-php needs.
 */
#[RequiresPhpExtension('redis')]
#[Group('falkordb')]
final class FalkorAdapterTest extends Tests\Contract\AbstractGraphAdapterContract
{
    #[\Override]
    protected function createAdapter(): Adapter\GraphAdapterInterface
    {
        $client = FalkorDB::connect([
            'host' => Tests\Env::require('FALKORDB_TEST_HOST'),
            'port' => (int) (Tests\Env::get('FALKORDB_TEST_PORT') ?? 6379),
            'context' => [],
        ]);

        return new Falkor\FalkorAdapter($client, Tests\Env::get('FALKORDB_TEST_GRAPH') ?? 'contract_test');
    }

    /**
     * Every name that is not a plain identifier.
     */
    #[\Override]
    protected static function unsupportedPropertyNames(): array
    {
        return array_column(iterator_to_array(self::unusualPropertyNames(), false), 0);
    }

    /**
     * A graph from the layout before nodes had qualified ids (nodes without
     * `_qualifiedId`) is emptied.
     */
    public function testSchemaUpgrade(): void
    {
        self::assertInstanceOf(Falkor\FalkorAdapter::class, $this->adapter);
        $this->adapter->raw("CREATE (:Node {id: 'OLD'})", readOnly: false);

        $this->store->ensureSchema();

        self::assertSame(0, $this->adapter->counts()->nodes());
    }
}
