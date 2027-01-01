<?php

declare(strict_types=1);

namespace App\Libraries;

use CodeIgniter\Shield\Entities\User;
use DateTimeImmutable;

/**
 * Regra de idade do conteúdo adulto. Sem data de nascimento, a conta é tratada como de menor.
 */
class AgeGate
{
    public const ADULT_AGE = 18;
    private const MAX_AGE  = 120;

    /** Administradores sempre veem tudo, porque precisam cuidar do catálogo. */
    private const MANAGERS = ['admin', 'superadmin'];

    public static function canViewAdult(?User $user): bool
    {
        if ($user === null) {
            return false;
        }

        return self::isManager($user) || self::isAdult($user->birth_date);
    }

    public static function isManager(?User $user): bool
    {
        return $user !== null && $user->inGroup(...self::MANAGERS);
    }

    public static function isAdult(?string $birthDate): bool
    {
        return $birthDate !== null
            && substr($birthDate, 0, 10) <= date('Y-m-d', strtotime('-' . self::ADULT_AGE . ' years'));
    }

    /** Aceita só datas reais no formato AAAA-MM-DD, no passado e de até 120 anos atrás. */
    public static function isValidBirthDate(mixed $value): bool
    {
        if (! is_string($value) || preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $value) !== 1) {
            return false;
        }

        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $date !== false
            && $date->format('Y-m-d') === $value
            && $value < date('Y-m-d')
            && $value > date('Y-m-d', strtotime('-' . self::MAX_AGE . ' years'));
    }
}
