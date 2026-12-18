<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Domain\Mfa;

use ChartaVacua\Identity\Domain\User\UserId;

/**
 * Persistence of TOTP enrolments, on the connection of the calling transaction.
 */
interface TotpRepository
{
    public function find(UserId $userId): ?TotpEnrolment;

    /** Like {@see self::find()}, and locks the row until the end of the transaction. */
    public function findForUpdate(UserId $userId): ?TotpEnrolment;

    /**
     * Stores a pending enrolment, or replaces the pending one of the user.
     *
     * @return bool false when the user already has a confirmed enrolment (nothing is changed)
     */
    public function startPending(UserId $userId, string $ciphertext, int $keyId, \DateTimeImmutable $now): bool;

    /**
     * Confirms a pending enrolment and records the step of the confirming code.
     *
     * @return bool false when there is no pending enrolment
     */
    public function confirm(UserId $userId, \DateTimeImmutable $now, int $step): bool;

    /**
     * Records `$step` as the last used step, only when it is greater than the stored one (one atomic conditional UPDATE).
     * Two concurrent requests with the same code cannot both succeed: the second one waits for the first
     * transaction and then finds the step already used.
     *
     * @return bool false when the enrolment is not confirmed or the step is not greater than the last used one
     */
    public function advanceStep(UserId $userId, int $step): bool;

    public function delete(UserId $userId): bool;
}
