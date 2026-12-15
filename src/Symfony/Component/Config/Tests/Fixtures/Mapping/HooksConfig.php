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
use Symfony\Component\Config\Definition\Builder\NodeDefinition;
use Symfony\Component\Config\Definition\Builder\VariableNodeDefinition;

final class HooksConfig
{
    private const SIGNALS = ['SIGINT' => 2, 'SIGTERM' => 15];

    /**
     * @param list<int>            $signals
     * @param list<string>         $hosts
     * @param array<string, mixed> $context
     */
    public function __construct(
        #[Node(normalize: 'parseSignals', default: [])]
        public readonly array $signals,
        #[Node(configure: 'replaceOnMerge', default: [])]
        public readonly array $hosts,
        #[Node(normalize: [self::class, 'parseLevel'], default: 0)]
        public readonly int $level,
        #[Node(definition: self::class.'::defineContext', info: 'Any value.', default: ['locale' => 'en'])]
        public readonly array $context,
    ) {
    }

    /**
     * @param list<int|string>|string $signals
     */
    private static function parseSignals(array|string $signals): array
    {
        return array_map(static fn (int|string $signal): int => self::SIGNALS[$signal] ?? $signal, (array) $signals);
    }

    public static function parseLevel(string $level): int
    {
        return ['debug' => 7, 'info' => 6][$level] ?? throw new \InvalidArgumentException(\sprintf('Unknown level "%s".', $level));
    }

    private static function replaceOnMerge(ArrayNodeDefinition $node): void
    {
        $node->performNoDeepMerging();
    }

    private static function defineContext(string $name): NodeDefinition
    {
        return new VariableNodeDefinition($name);
    }
}
