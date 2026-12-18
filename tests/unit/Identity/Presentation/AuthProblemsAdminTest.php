<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\Identity\Presentation;

use ChartaVacua\Identity\Auth\Principal;
use ChartaVacua\Identity\IdentityErrorCode;
use ChartaVacua\Identity\IdentityException;
use ChartaVacua\Identity\Presentation\Http\AuthProblems;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The status and the field of the admin API failures (E15_T003).
 */
#[CoversClass(AuthProblems::class)]
#[CoversClass(Principal::class)]
final class AuthProblemsAdminTest extends TestCase
{
    /**
     * @return iterable<string, array{IdentityErrorCode, int, ?string}>
     */
    public static function mapping(): iterable
    {
        yield 'unknown user' => [IdentityErrorCode::UserNotFound, 404, null];
        yield 'username taken' => [IdentityErrorCode::UserUsernameTaken, 409, null];
        yield 'email taken' => [IdentityErrorCode::UserEmailTaken, 409, null];
        yield 'disabled' => [IdentityErrorCode::UserDisabled, 409, null];
        yield 'last admin' => [IdentityErrorCode::RoleLastAdmin, 409, null];
        yield 'invalid username' => [IdentityErrorCode::UserInvalidUsername, 422, '/username'];
        yield 'invalid email' => [IdentityErrorCode::UserInvalidEmail, 422, '/email'];
        yield 'invalid display name' => [IdentityErrorCode::UserInvalidDisplayName, 422, '/displayName'];
        yield 'self disable' => [IdentityErrorCode::UserSelfDisable, 422, '/status'];
    }

    #[Test]
    #[DataProvider('mapping')]
    public function eachAdminFailureHasAStatusAndWhereNeededAField(IdentityErrorCode $code, int $status, ?string $field): void
    {
        $problem = AuthProblems::from(new IdentityException($code, 'x'));

        self::assertNotNull($problem);
        self::assertSame($status, $problem->status);
        self::assertSame($field === null ? [] : [$field], array_map(static fn($error): string => $error->field, $problem->errors));
    }

    #[Test]
    public function aFieldInTheContextWinsAndNamesTheMemberOfTheRequest(): void
    {
        $role = AuthProblems::from(new IdentityException(IdentityErrorCode::RoleUnknown, 'x', ['field' => 'roles']));
        $filter = AuthProblems::from(new IdentityException(IdentityErrorCode::UserInvalidFilter, 'x', ['field' => 'cursor']));

        self::assertNotNull($role);
        self::assertNotNull($filter);
        self::assertSame(422, $role->status);
        self::assertSame('/roles', $role->errors[0]->field);
        self::assertSame(422, $filter->status);
        self::assertSame('/cursor', $filter->errors[0]->field);
    }

    #[Test]
    public function onlyTheOperatorPrincipalIsAnOperator(): void
    {
        self::assertTrue(Principal::operator()->isOperator());
    }
}
