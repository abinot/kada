<?php

namespace App\Core\Plugins;

use Closure;
use Illuminate\Contracts\View\View;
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

    /** @var array<string, true> */
    private array $dispatching = [];

    public function register(string $name, Closure $callback, int $priority = 10): void
    {
        $this->hooks[$name][] = [
            'priority' => $priority,
            'callback' => $callback,
            'sequence' => $this->sequence++,
        ];
    }

    /**
     * @param  Closure(array<string, mixed>): (string|View|Stringable|null)  $callback
     */
    public function add(string $name, Closure $callback, int $priority = 10): void
    {
        $this->register($name, $callback, $priority);
    }

    public function has(string $name): bool
    {
        return ($this->hooks[$name] ?? []) !== [];
    }

    /** @return list<array{priority: int, callback: Closure, sequence: int}> */
    private function callbacks(string $name): array
    {
        $callbacks = $this->hooks[$name] ?? [];

        if ($callbacks === []) {
            return [];
        }

        usort($callbacks, function (array $left, array $right): int {
            return [$left['priority'], $left['sequence']] <=> [$right['priority'], $right['sequence']];
        });

        return $callbacks;
    }

    /**
     * Dispatch a non-rendering event. Re-entry is blocked even through other plugins.
     *
     * @param  array<string, mixed>  $context
     */
    public function dispatch(string $name, array $context = []): bool
    {
        if (isset($this->dispatching[$name])) {
            return false;
        }

        $this->dispatching[$name] = true;
        $handled = false;

        try {
            foreach ($this->callbacks($name) as $entry) {
                try {
                    if (($entry['callback'])($context) !== false) {
                        $handled = true;
                    }
                } catch (\Throwable $exception) {
                    report($exception);
                }
            }
        } finally {
            unset($this->dispatching[$name]);
        }

        return $handled;
    }

    /**
     * @param  array<string, mixed>  $settings
     * @param  array<string, mixed>  $previous
     */
    public function validateSettings(string $slug, array $settings, array $previous): void
    {
        foreach ($this->callbacks('settings.validate.'.$slug) as $entry) {
            ($entry['callback'])($settings, $previous);
        }
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<int, string>
     */
    public function run(string $name, array $context = []): array
    {
        $output = [];

        foreach ($this->callbacks($name) as $entry) {
            try {
                $result = ($entry['callback'])($context);
                if ($result instanceof View) {
                    $result = $result->render();
                }

                if ($result instanceof Stringable) {
                    $result = (string) $result;
                }
            } catch (\Throwable) {
                continue;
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
