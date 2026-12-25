<?php

namespace App\Enums;

enum PluginType: string
{
    case Module = 'module';
    case Plugin = 'plugin';

    public function label(): string
    {
        return match ($this) {
            self::Module => 'ماژول اجباری',
            self::Plugin => 'افزونه',
        };
    }
}
