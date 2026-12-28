<?php

namespace tests\unit\Espo\Modules\McPwa\Api;

use Espo\Core\Api\Request;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Conflict;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Utils\Config;
use Espo\Entities\User;
use Espo\Modules\McPwa\Api\PostSubscription;
use Espo\Modules\McPwa\Classes\Push\SubscriptionRemover;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;

/**
 * - A scope-restricted OAuth token must not register a push subscription:
 *   the subscription would receive the text of all notifications of the user.
 * - At the limit of subscriptions per user the stale row is replaced, the new one is not refused.
 * - Rows are deleted for real, and a row only marked as deleted is purged
 *   before the same endpoint subscribes again (unique endpoint hash).
 */
class PostSubscriptionTest extends TestCase
{
    private const ENDPOINT = 'https://fcm.googleapis.com/fcm/send/abc123';

    /**
     * @return array<string, array{bool, array<int, string>}>
     */
    public static function restrictedTokenProvider(): array
    {
        // [isAdmin, token scopes]
        return [
            'regular user, scoped token' => [false, ['Account']],
            'admin, token without admin scope' => [true, ['Account']],
            'admin, token with admin scope' => [true, ['Admin', 'Account']],
            'regular user, empty scope list' => [false, []],
        ];
    }

    /**
     * @param array<int, string> $scopes
     */
    #[DataProvider('restrictedTokenProvider')]
    public function testScopeRestrictedTokenIsRefused(bool $isAdmin, array $scopes): void
    {
        $action = $this->createAction($this->createUser($isAdmin, $scopes));

        $this->expectException(Forbidden::class);
        $this->expectExceptionMessage('Not allowed for a scope-restricted token.');

        $action->process($this->createRequest(new stdClass()));
    }

    /**
     * @return array<string, array{bool}>
     */
    public static function sessionLoginProvider(): array
    {
        return [
            'regular user' => [false],
            'admin' => [true],
        ];
    }

    #[DataProvider('sessionLoginProvider')]
    public function testSessionLoginPassesTheScopeGuard(bool $isAdmin): void
    {
        $action = $this->createAction($this->createUser($isAdmin, null));

        // The empty body fails the next check (endpoint validation),
        // which shows that the scope guard let the request through.
        $this->expectException(BadRequest::class);
        $this->expectExceptionMessage('Invalid endpoint.');

        $action->process($this->createRequest(new stdClass()));
    }

    public function testUnsubscribeDeletesTheRowForReal(): void
    {
        $row = $this->createStub(Entity::class);
        $row->method('getId')->willReturn('sub-1');

        // The lookup is scoped to the current user: nobody can remove another
        // user's subscription by its endpoint.
        $entityManager = $this->createEntityManager(
            $row,
            ['endpointHash' => hash('sha256', self::ENDPOINT), 'userId' => 'user-1']
        );
        // Marking the row as deleted would keep the unique endpoint hash.
        $entityManager->expects($this->never())->method('removeEntity');

        $remover = $this->createMock(SubscriptionRemover::class);
        $remover->expects($this->once())->method('remove')->with('sub-1');

        $action = $this->createAction($this->createUser(false, null), $entityManager, $remover);

        $action->process($this->createRequest($this->createBody('unsubscribe')));
    }

    public function testSubscribeFindsTheBrowserByTheIndexedHash(): void
    {
        $row = $this->createStub(Entity::class);
        $row->method('get')->willReturnCallback(fn (string $name) => $name === 'userId' ? 'user-1' : null);

        // The endpoint column (text) has no index; the hash column has a unique index.
        $entityManager = $this->createEntityManager($row, ['endpointHash' => hash('sha256', self::ENDPOINT)]);
        $entityManager->expects($this->once())->method('saveEntity')->with($row);
        $entityManager->expects($this->never())->method('createEntity');

        $action = $this->createAction($this->createUser(false, null), $entityManager);

        $action->process($this->createRequest($this->createBody('subscribe')));
    }

    public function testUnchangedRecentSubscriptionIsNotWrittenAgain(): void
    {
        $values = [
            'userId' => 'user-1',
            'publicKey' => str_repeat('A', 87),
            'authKey' => str_repeat('B', 22),
            'platform' => 'Android',
            'userAgent' => null,
            'modifiedAt' => gmdate('Y-m-d H:i:s', time() - 60),
        ];

        $row = $this->createStub(Entity::class);
        $row->method('get')->willReturnCallback(fn (string $name) => $values[$name] ?? null);

        // The browser sends its subscription on each page load.
        $entityManager = $this->createEntityManager($row, ['endpointHash' => hash('sha256', self::ENDPOINT)]);
        $entityManager->expects($this->never())->method('saveEntity');

        $action = $this->createAction($this->createUser(false, null), $entityManager);

        $action->process($this->createRequest($this->createBody('subscribe')));
    }

    public function testUnchangedOldSubscriptionIsWrittenAgain(): void
    {
        $values = [
            'userId' => 'user-1',
            'publicKey' => str_repeat('A', 87),
            'authKey' => str_repeat('B', 22),
            'platform' => 'Android',
            'userAgent' => null,
            'modifiedAt' => gmdate('Y-m-d H:i:s', time() - 13 * 3600),
        ];

        $row = $this->createStub(Entity::class);
        $row->method('get')->willReturnCallback(fn (string $name) => $values[$name] ?? null);

        // After 12 hours the record is saved again, so its date shows the browser is in use.
        $entityManager = $this->createEntityManager($row, ['endpointHash' => hash('sha256', self::ENDPOINT)]);
        $entityManager->expects($this->once())->method('saveEntity')->with($row);

        $action = $this->createAction($this->createUser(false, null), $entityManager);

        $action->process($this->createRequest($this->createBody('subscribe')));
    }

    public function testBrowserOfAnotherUserIsNotTakenOver(): void
    {
        $row = $this->createStub(Entity::class);
        $row->method('get')->willReturnCallback(fn (string $name) => $name === 'userId' ? 'user-2' : null);

        $entityManager = $this->createEntityManager($row, ['endpointHash' => hash('sha256', self::ENDPOINT)]);
        $entityManager->expects($this->never())->method('saveEntity');

        $action = $this->createAction($this->createUser(false, null), $entityManager);

        $this->expectException(Conflict::class);

        $action->process($this->createRequest($this->createBody('subscribe')));
    }

    public function testNewSubscriptionPurgesAMarkedRowWithTheSameEndpointFirst(): void
    {
        $calls = [];

        $entityManager = $this->createEntityManager(null);
        $entityManager->expects($this->once())
            ->method('createEntity')
            ->willReturnCallback(function (string $entityType, array $data) use (&$calls) {
                $calls[] = 'create:' . $data['endpointHash'];

                return $this->createStub(Entity::class);
            });

        $remover = $this->createMock(SubscriptionRemover::class);
        $remover->expects($this->once())
            ->method('purgeMarkedDeleted')
            ->willReturnCallback(function (?string $hash) use (&$calls) {
                $calls[] = 'purge:' . $hash;

                return 1;
            });

        $action = $this->createAction($this->createUser(false, null), $entityManager, $remover);

        $action->process($this->createRequest($this->createBody('subscribe')));

        $hash = hash('sha256', self::ENDPOINT);

        $this->assertSame(['purge:' . $hash, 'create:' . $hash], $calls);
    }

    public function testAtTheLimitTheStaleRowIsRemovedAndTheNewSubscriptionIsSaved(): void
    {
        $stale = $this->createStub(Entity::class);
        $stale->method('getId')->willReturn('stale-1');

        $entityManager = $this->createEntityManager(null, null, 10, [$stale]);
        $entityManager->expects($this->once())->method('createEntity')
            ->willReturn($this->createStub(Entity::class));

        $remover = $this->createMock(SubscriptionRemover::class);
        $remover->expects($this->once())->method('remove')->with('stale-1');

        $action = $this->createAction($this->createUser(false, null), $entityManager, $remover);

        $action->process($this->createRequest($this->createBody('subscribe')));
    }

    public function testAboveTheLimitEnoughRowsAreRemovedToLeaveRoomForTheNewOne(): void
    {
        $limitArgs = null;

        $select = $this->createStub(RDBSelectBuilder::class);
        $select->method('findOne')->willReturn(null);
        $select->method('count')->willReturn(12);
        $select->method('order')->willReturnSelf();
        $select->method('limit')->willReturnCallback(function (int $offset, int $limit) use (&$limitArgs, $select) {
            $limitArgs = [$offset, $limit];

            return $select;
        });
        $select->method('find')->willReturn(new EntityCollection([]));

        $repository = $this->createStub(RDBRepository::class);
        $repository->method('where')->willReturn($select);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepository')->willReturn($repository);
        $entityManager->expects($this->once())->method('createEntity')
            ->willReturn($this->createStub(Entity::class));

        $action = $this->createAction($this->createUser(false, null), $entityManager);

        $action->process($this->createRequest($this->createBody('subscribe')));

        // 12 rows, the limit is 10: 3 are removed, 9 stay, the new one makes 10.
        $this->assertSame([0, 3], $limitArgs);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function actionProvider(): array
    {
        return ['subscribe' => ['subscribe'], 'unsubscribe' => ['unsubscribe']];
    }

    #[DataProvider('actionProvider')]
    public function testNothingIsStoredOrRemovedWhileLoggedInAsAnotherUser(string $action): void
    {
        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->expects($this->never())->method('getRDBRepository');
        $entityManager->expects($this->never())->method('createEntity');
        $entityManager->expects($this->never())->method('saveEntity');

        $remover = $this->createMock(SubscriptionRemover::class);
        $remover->expects($this->never())->method('remove');

        $postSubscription = $this->createAction($this->createUser(true, null, 'admin-1'), $entityManager, $remover);

        $response = $postSubscription->process($this->createRequest($this->createBody($action)));

        $this->assertSame(200, $response->getStatusCode());
    }

    public function testBelowTheLimitNothingIsRemoved(): void
    {
        $entityManager = $this->createEntityManager(null, null, 9);
        $entityManager->expects($this->once())->method('createEntity')
            ->willReturn($this->createStub(Entity::class));

        $remover = $this->createMock(SubscriptionRemover::class);
        $remover->expects($this->never())->method('remove');

        $action = $this->createAction($this->createUser(false, null), $entityManager, $remover);

        $action->process($this->createRequest($this->createBody('subscribe')));
    }

    /**
     * @param ?array<int, string> $scopes
     */
    private function createUser(bool $isAdmin, ?array $scopes, ?string $actorId = null): User
    {
        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn('user-1');
        $user->method('getUserName')->willReturn('jdoe');
        $user->method('isPortal')->willReturn(false);
        $user->method('isRegular')->willReturn(!$isAdmin);
        $user->method('isAdmin')->willReturn($isAdmin);
        $user->method('get')->willReturnCallback(fn (string $name) => match ($name) {
            'scopes' => $scopes,
            'loginAsUserActorId' => $actorId,
            default => null,
        });

        return $user;
    }

    /**
     * An entity manager whose PwaSubscription lookup returns $found and counts 0 rows.
     *
     * @param ?array<string, mixed> $expectedWhere The only lookup that must be made.
     * @param int $count The number of rows of the user.
     * @param Entity[] $stale The rows that the stale-row query returns.
     * @return EntityManager&\PHPUnit\Framework\MockObject\MockObject
     */
    private function createEntityManager(
        ?Entity $found,
        ?array $expectedWhere = null,
        int $count = 0,
        array $stale = [],
    ): EntityManager
    {
        $select = $this->createStub(RDBSelectBuilder::class);
        $select->method('findOne')->willReturn($found);
        $select->method('count')->willReturn($count);
        $select->method('order')->willReturnSelf();
        $select->method('limit')->willReturnSelf();
        $select->method('find')->willReturn(new EntityCollection($stale));

        if ($expectedWhere !== null) {
            $repository = $this->createMock(RDBRepository::class);
            $repository->expects($this->once())->method('where')->with($expectedWhere)->willReturn($select);
        } else {
            $repository = $this->createStub(RDBRepository::class);
            $repository->method('where')->willReturn($select);
        }

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepository')->willReturn($repository);

        return $entityManager;
    }

    private function createAction(
        User $user,
        ?EntityManager $entityManager = null,
        ?SubscriptionRemover $remover = null,
    ): PostSubscription {
        $config = $this->createStub(Config::class);
        $config->method('get')->willReturnCallback(
            fn (string $name) => in_array($name, ['pwaEnabled', 'pwaPushEnabled'], true) ? true : null
        );

        return new PostSubscription(
            $config,
            $entityManager ?? $this->createStub(EntityManager::class),
            $user,
            $remover ?? $this->createStub(SubscriptionRemover::class),
        );
    }

    private function createBody(string $action): stdClass
    {
        return (object) [
            'action' => $action,
            'subscription' => (object) [
                'endpoint' => self::ENDPOINT,
                'keys' => (object) [
                    'p256dh' => str_repeat('A', 87),
                    'auth' => str_repeat('B', 22),
                ],
            ],
            'platform' => 'Android',
        ];
    }

    private function createRequest(stdClass $body): Request
    {
        $request = $this->createStub(Request::class);
        $request->method('getHeader')->willReturnCallback(
            fn (string $name) => $name === 'X-Requested-With' ? 'XMLHttpRequest' : null
        );
        $request->method('getParsedBody')->willReturn($body);

        return $request;
    }
}
