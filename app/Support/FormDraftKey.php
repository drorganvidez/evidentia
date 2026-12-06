<?php

namespace App\Support;

final class FormDraftKey
{
    private const PREFIX = 'evidentia.form-draft.v1';

    public static function evidence(int $userId, ?int $evidenceId = null): string
    {
        return self::make($userId, 'evidence', $evidenceId);
    }

    public static function minutes(int $userId, ?int $minutesId = null): string
    {
        return self::make($userId, 'minutes', $minutesId);
    }

    private static function make(int $userId, string $type, ?int $id): string
    {
        return self::PREFIX.':'.$userId.':'.$type.':'.($id ?? 'new');
    }
}
