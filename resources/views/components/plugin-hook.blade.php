@props(['name', 'context' => []])

{!! app(\App\Core\Plugins\PluginHooks::class)->render($name, $context) !!}
