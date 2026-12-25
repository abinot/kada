<?php

namespace App\Enums;

enum PluginScope: string
{
    case Global = 'global';
    case User = 'user';
    case Team = 'team';
    case Project = 'project';
    case Record = 'record';
    case Template = 'template';

    public function label(): string
    {
        return match ($this) {
            self::Global => 'کل سامانه',
            self::User => 'کاربر',
            self::Team => 'تیم',
            self::Project => 'پروژه',
            self::Record => 'رکورد',
            self::Template => 'چهارچوب',
        };
    }

    public function scopeKey(int|string|null $scopeId = null): string
    {
        if ($this === self::Global) {
            return self::Global->value;
        }

        return $this->value.':'.$scopeId;
    }

    public function requiresId(): bool
    {
        return $this !== self::Global;
    }
}
