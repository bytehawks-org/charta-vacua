<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Domain\User;

use ChartaVacua\Identity\IdentityException;

/**
 * Persistence of users. Every method runs on the connection of the calling
 * transaction (the use case owns the boundary).
 */
interface UserRepository
{
    /**
     * @throws IdentityException `identity.user.username_taken` or `identity.user.email_taken`
     */
    public function insert(User $user): void;

    public function find(UserId $id): ?User;

    public function findByUsername(Username $username): ?User;

    /**
     * Like {@see self::find()} but locks the row until the transaction ends.
     */
    public function findForUpdate(UserId $id): ?User;

    /**
     * Users ordered by username.
     *
     * @return list<User>
     */
    public function list(int $limit): array;

    /**
     * One page of users ordered by username, for the admin API (keyset paging).
     *
     * @param string|null $usernamePrefix lowercase prefix of the username
     * @param string|null $after only usernames greater than this one
     *
     * @return list<User>
     */
    public function page(?UserStatus $status, ?string $usernamePrefix, ?string $after, int $limit): array;

    /**
     * Stores the display name and the email address (null clears it) and sets `updated_at`.
     *
     * @throws IdentityException `identity.user.email_taken`
     *
     * @return bool false when the user does not exist
     */
    public function updateProfile(UserId $id, string $displayName, ?Email $email, \DateTimeImmutable $now): bool;

    /**
     * Sets the status to active (idempotent).
     *
     * @return bool false when the user does not exist
     */
    public function enable(UserId $id, \DateTimeImmutable $now): bool;

    /**
     * Stores a new hash and sets `password_changed_at` and `updated_at`.
     *
     * @return bool false when the user does not exist
     */
    public function setPasswordHash(UserId $id, string $hash, \DateTimeImmutable $now): bool;

    /**
     * Sets the status to disabled (idempotent).
     *
     * @return bool false when the user does not exist
     */
    public function disable(UserId $id, \DateTimeImmutable $now): bool;

    /**
     * Stores `last_login_at` and, when `$newHash` is given, a hash made with newer cost parameters.
     * A rehash does not change `password_changed_at`: the password is the same.
     *
     * @return bool false when the user does not exist
     */
    public function recordLogin(UserId $id, \DateTimeImmutable $now, ?string $newHash): bool;
}
