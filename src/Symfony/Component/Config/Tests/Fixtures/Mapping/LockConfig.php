<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Config\Tests\Fixtures\Mapping;

use Symfony\Component\Config\Definition\Attribute\Node;
use Symfony\Component\Config\Definition\Builder\ArrayNodeDefinition;

/**
 * The configuration of LockBundle, whose stores are strings or arrays.
 */
#[Node(acceptAndWrap: ['string', 'array'], wrapKey: 'resources', configure: 'configureNode')]
final class LockConfig
{
    /**
     * @param array<string, list<string|array{service_id: string, advisory: bool}>> $resources
     */
    public function __construct(
        #[Node(default: true)]
        public readonly bool $enabled,
        #[Node(
            singular: 'resource',
            info: 'Defaults to a "default" resource using the semaphore store when it is supported, the flock store otherwise.',
            acceptAndWrap: ['string'],
            wrapKey: 'default',
            normalize: 'normalizeResources',
            definition: 'defineResources',
        )]
        public readonly array $resources = [],
    ) {
    }

    private static function configureNode(ArrayNodeDefinition $node): void
    {
        $node->normalizeKeys(false)->canBeDisabled();
    }

    /**
     * Turns a list of stores, or of resources that have a name and a value, into a map of resources.
     */
    private static function normalizeResources(array $resources): array
    {
        if (!array_is_list($resources)) {
            return isset($resources['service_id']) ? ['default' => $resources] : $resources;
        }

        $normalized = [];
        foreach ($resources as $resource) {
            [$name, $store] = \is_array($resource) && isset($resource['name'])
                ? [$resource['name'], $resource['value']]
                : ['default', $resource];
            $normalized[] = [$name => \is_array($store) && !array_is_list($store) ? [$store] : $store];
        }

        return array_merge_recursive([], ...$normalized);
    }

    /**
     * Describes the stores, as no node can be derived from a list of strings and arrays.
     */
    private static function defineResources(string $name): ArrayNodeDefinition
    {
        $node = new ArrayNodeDefinition($name);
        $node
            ->normalizeKeys(false)
            ->useAttributeAsKey('name')
            ->prototype('array')
                ->info('Each store is a DSN, a store keyword, the id of a service holding a connection, or an array with a "service_id" key and an "advisory" key.')
                ->performNoDeepMerging()
                ->acceptAndWrap(['string'])
                ->beforeNormalization()->ifNull()->then(static fn () => ['null'])->end()
                ->beforeNormalization()
                    ->ifTrue(static fn ($v) => \is_array($v) && (isset($v['service_id']) || isset($v['advisory'])))
                    ->then(static fn ($v) => [$v])
                ->end()
                ->variablePrototype()
                    ->beforeNormalization()
                        ->ifArray()
                        ->then(static fn ($v) => ['service_id' => $v['service_id'] ?? null, 'advisory' => $v['advisory'] ?? false] + $v)
                    ->end()
                    ->validate()
                        ->ifTrue(static fn ($v) => \is_array($v) && (2 !== \count($v) || !\is_string($v['service_id']) || !\is_bool($v['advisory'])))
                        ->thenInvalid('A lock store must be a string or an array with a "service_id" string and an optional "advisory" boolean, got %s.')
                    ->end()
                ->end()
            ->end();

        return $node;
    }
}
