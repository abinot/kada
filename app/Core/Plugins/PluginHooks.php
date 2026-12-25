<?php

namespace App\Core\Plugins;

use Closure;
use Illuminate\Contracts\View\View;
use Illuminate\Support\HtmlString;
use Stringable;

/**
 * Lightweight extension points that let official plugins and installed
 * third-party plugins render UI fragments into core pages.
 */
class PluginHooks
{
    /**
     * @var array<string, array<int, array{priority: int, callback: Closure, sequence: int}>>
     */
    private array $hooks = [];

    private int $sequence = 0;

    public function register(string $name, Closure $callback, int $priority = 10): void
    {
        $this->hooks[$name][] = [
            'priority' => $priority,
            'callback' => $callback,
            'sequence' => $this->sequence++,
        ];
    }

    /**
     * @param  Closure(array<string, mixed>): (string|View|HtmlString|Stringable|null)  $callback
     */
    public function add(string $name, Closure $callback, int $priority = 10): void
    {
        $this->register($name, $callback, $priority);
    }

    public function has(string $name): bool
    {
        return ($this->hooks[$name] ?? []) !== [];
    }

    /**
     * Run every callback registered for a hook and gather its output.
     *
     * @param  array<string, mixed>  $context
     * @return array<int, string>
     */
    public function run(string $name, array $context = []): array
    {
        $callbacks = $this->hooks[$name] ?? [];

        if ($callbacks === []) {
            return [];
        }

        usort($callbacks, function (array $left, array $right): int {
            return [$left['priority'], $left['sequence']] <=> [$right['priority'], $right['sequence']];
        });

        $output = [];

        foreach ($callbacks as $entry) {
            try {
                $result = ($entry['callback'])($context);
            } catch (\Throwable) {
                continue;
            }

            if ($result instanceof View) {
                $result = $result->render();
            }

            if ($result instanceof Stringable || $result instanceof HtmlString) {
                $result = (string) $result;
            }

            if (is_string($result) && trim($result) !== '') {
                $output[] = $result;
            }
        }

        return $output;
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public function render(string $name, array $context = []): string
    {
        $parts = $this->run($name, $context);

        return $parts === [] ? '' : implode("\n", $parts);
    }
}
