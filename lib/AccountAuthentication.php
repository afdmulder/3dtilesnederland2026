<?php
declare(strict_types=1);

final class AccountAuthentication
{
    // Validate before hashing; bcrypt must never silently truncate input.
    public static function hashPassword(string $password): string
    {
        if (!mb_check_encoding($password, 'UTF-8') || mb_strlen($password) < 12 || strlen($password) > 72 || str_contains($password, "\0")) {
            throw new InvalidArgumentException('Password must contain at least 12 characters and at most 72 UTF-8 bytes.');
        }
        return password_hash($password, PASSWORD_BCRYPT);
    }
}
