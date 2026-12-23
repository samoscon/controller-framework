<?php

declare(strict_types=1);

namespace controllerframework\tests\Unit;

use controllerframework\members\MemberComposite;
use controllerframework\members\MemberTypeImplementation;
use controllerframework\registry\Registry;
use model\Member as ClientMember;
use PDO;
use PHPUnit\Framework\TestCase;

final class FixtureMemberType extends MemberTypeImplementation
{
    public function getYearlyParticipationFee(\model\Member $member): int
    {
        return 120;
    }

    public function calculateProRataFee(float $fee): float
    {
        return $fee * 0.75;
    }
}

final class MemberDomainTest extends TestCase
{
    private PDO $db;

    protected function setUp(): void
    {
        Registry::reset();
        ClientMember::$attributes = [
            'name' => 'Test',
            'lastname' => 'User',
            'active' => 1,
            'role' => 'A',
        ];

        $this->db = new PDO('sqlite::memory:');
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $this->db->exec(
            'CREATE TABLE member (' .
            'id INTEGER PRIMARY KEY AUTOINCREMENT, ' .
            'description TEXT NOT NULL DEFAULT "", ' .
            'classification TEXT NULL, ' .
            'parent_id INTEGER NULL, ' .
            'name TEXT NULL, ' .
            'role TEXT NULL, ' .
            'active INTEGER NULL, ' .
            'subscriptionuntil TEXT NULL, ' .
            'duedate TEXT NULL' .
            ')'
        );
        Registry::instance()->setDb($this->db);
    }

    protected function tearDown(): void
    {
        Registry::reset();
    }

    public function testMemberStatusAndAdministratorRules(): void
    {
        $member = $this->createMember(['active' => 1, 'role' => 'U']);
        self::assertFalse($member->isRejected());
        self::assertFalse($member->isAdministrator());

        $member = $this->createMember(['active' => 0, 'role' => 'A']);
        self::assertTrue($member->isRejected());
        self::assertTrue($member->isAdministrator());
    }

    public function testShouldExtendMembershipUsesRelativeTwoMonthBoundary(): void
    {
        $member = $this->createMember([
            'subscriptionuntil' => (new \DateTimeImmutable('today + 1 month'))->format('Y-m-d'),
        ]);
        self::assertTrue($member->shouldExtendMembership());

        $member = $this->createMember([
            'subscriptionuntil' => (new \DateTimeImmutable('today + 2 months'))->format('Y-m-d'),
        ]);
        self::assertFalse($member->shouldExtendMembership());

        $member = $this->createMember([
            'subscriptionuntil' => (new \DateTimeImmutable('today + 3 months'))->format('Y-m-d'),
        ]);
        self::assertFalse($member->shouldExtendMembership());
    }

    public function testSubscriptionPeriodOverHandlesPastTodayAndFutureDates(): void
    {
        $yesterday = $this->createMember([
            'duedate' => (new \DateTimeImmutable('yesterday'))->format('Y-m-d'),
        ]);
        $today = $this->createMember([
            'duedate' => (new \DateTimeImmutable('today'))->format('Y-m-d'),
        ]);
        $tomorrow = $this->createMember([
            'duedate' => (new \DateTimeImmutable('tomorrow'))->format('Y-m-d'),
        ]);

        self::assertTrue($yesterday->subscriptionPeriodOver());
        self::assertFalse($today->subscriptionPeriodOver());
        self::assertFalse($tomorrow->subscriptionPeriodOver());
    }

    public function testSubscriptionPeriodOverAcceptsSlashSeparatedDate(): void
    {
        $member = $this->createMember([
            'duedate' => (new \DateTimeImmutable('yesterday'))->format('d/m/Y'),
        ]);

        self::assertTrue($member->subscriptionPeriodOver());
    }

    public function testYearlyFeeUsesMemberTypeAndProRataCalculation(): void
    {
        $member = $this->createMember([]);
        $member->membertypeimplementation = new FixtureMemberType();

        self::assertSame(90.0, $member->getYearlyfee());
    }

    public function testTotalAmountReceivedIncludesOnlyPaidPayments(): void
    {
        $member = $this->createMember([]);
        $member->payments = [
            (object) ['status' => 'paid', 'amount' => 25.5],
            (object) ['status' => 'pending', 'amount' => 80],
            (object) ['status' => 'paid', 'amount' => 14.5],
        ];

        self::assertSame(40.0, $member->getTotalAmountReceived());
    }

    public function testCompositeLoadsChildrenFromMemberTable(): void
    {
        $this->insertMember(10, null, 'parent');
        $firstChild = $this->insertMember(null, 10, 'first child');
        $secondChild = $this->insertMember(null, 10, 'second child');

        $children = (new MemberComposite(10))->getChildren();

        self::assertSame(2, $children->count());
        self::assertSame($firstChild, $children->getObjectBy($firstChild)?->getId());
        self::assertSame($secondChild, $children->getObjectBy($secondChild)?->getId());
    }

    public function testCompositeCannotBeDeleted(): void
    {
        $composite = new MemberComposite(10);

        $this->expectException(\Exception::class);
        $this->expectExceptionMessage(MemberComposite::class . ' can not be deleted.');
        $composite->delete();
    }

    private function createMember(array $attributes): ClientMember
    {
        return ClientMember::getInstance(array_merge(
            ['id' => 1, 'active' => 1, 'role' => 'U'],
            $attributes
        ));
    }

    private function insertMember(?int $id, ?int $parentId, string $name): int
    {
        if ($id === null) {
            $statement = $this->db->prepare(
                'INSERT INTO member (parent_id, name) VALUES (:parent_id, :name)'
            );
            $statement->execute([':parent_id' => $parentId, ':name' => $name]);

            return (int) $this->db->lastInsertId();
        }

        $statement = $this->db->prepare(
            'INSERT INTO member (id, parent_id, name) VALUES (:id, :parent_id, :name)'
        );
        $statement->execute([':id' => $id, ':parent_id' => $parentId, ':name' => $name]);

        return $id;
    }
}
