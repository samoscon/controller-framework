<?php

declare(strict_types=1);

namespace controllerframework\tests\Unit;

use controllerframework\db\ObjectMap;
use controllerframework\registry\Registry;
use model\SqliteFixtureObject;
use model\SqliteFixtureObjectMapper;
use PDO;
use PHPUnit\Framework\TestCase;

final class DatabaseTest extends TestCase
{
    private PDO $db;

    protected function setUp(): void
    {
        Registry::reset();

        $this->db = new PDO('sqlite::memory:');
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $this->db->exec(
            'CREATE TABLE test_objects (' .
            'id INTEGER PRIMARY KEY AUTOINCREMENT, ' .
            'description TEXT NOT NULL DEFAULT "", ' .
            'classification TEXT NULL, ' .
            'parent_id INTEGER NULL, ' .
            'name TEXT NULL' .
            ')'
        );

        Registry::instance()->setDb($this->db);
    }

    protected function tearDown(): void
    {
        Registry::reset();
    }

    public function testRegistryReturnsInjectedPdoConnection(): void
    {
        self::assertSame($this->db, Registry::instance()->getDb());
    }

    public function testMapperFindReturnsAndCachesDomainObject(): void
    {
        $id = $this->insertRow('first object', 'A');
        $mapper = new SqliteFixtureObjectMapper();

        $object = $mapper->find(SqliteFixtureObject::class, $id);

        self::assertInstanceOf(SqliteFixtureObject::class, $object);
        self::assertSame($id, $object->getId());
        self::assertSame('first object', $object->description);
        self::assertSame('A', $object->classification);
        self::assertSame($object, $mapper->find(SqliteFixtureObject::class, $id));
    }

    public function testMapperFindThrowsWhenIdDoesNotExist(): void
    {
        $mapper = new SqliteFixtureObjectMapper();

        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('test_objects with id 999 does not exist.');
        $mapper->find(SqliteFixtureObject::class, 999);
    }

    public function testFindAllReturnsObjectMapWithObjectsById(): void
    {
        $firstId = $this->insertRow('first', null);
        $secondId = $this->insertRow('second', null);
        $objects = (new SqliteFixtureObjectMapper())->findAll(SqliteFixtureObject::class);

        self::assertInstanceOf(ObjectMap::class, $objects);
        self::assertSame(2, $objects->count());
        self::assertSame($firstId, $objects->getObjectBy($firstId)?->getId());
        self::assertSame('second', $objects->getObjectBy($secondId)?->description);
        self::assertNull($objects->getObjectBy(999));
    }

    public function testDomainObjectInsertAndUpdatePersistAllowedProperties(): void
    {
        $object = SqliteFixtureObject::insert([
            'description' => 'created',
            'classification' => 'initial',
            'name' => 'alpha',
        ]);

        self::assertInstanceOf(SqliteFixtureObject::class, $object);
        self::assertSame('created', $object->description);
        self::assertSame('alpha', $object->name);

        $updated = $object->update(['description' => 'updated', 'name' => 'beta']);

        self::assertSame($object->getId(), $updated->getId());
        self::assertSame('updated', $updated->description);
        self::assertSame('beta', $updated->name);
    }

    public function testMapperEmptyUpdateIsNoOp(): void
    {
        $id = $this->insertRow('unchanged', null);
        $mapper = new SqliteFixtureObjectMapper();
        $object = $mapper->find(SqliteFixtureObject::class, $id);

        self::assertSame($object, $mapper->update($object, []));
        self::assertSame('unchanged', $this->readDescription($id));
        self::assertSame($object, $mapper->find(SqliteFixtureObject::class, $id));
    }

    public function testMapperCreateObjectHydratesDynamicProperties(): void
    {
        $object = (new SqliteFixtureObjectMapper())->createObject(SqliteFixtureObject::class, [
            'id' => 77,
            'description' => 'created directly',
            'classification' => 'fixture',
            'name' => 'direct object',
        ]);

        self::assertInstanceOf(SqliteFixtureObject::class, $object);
        self::assertSame(77, $object->getId());
        self::assertSame('created directly', $object->description);
        self::assertSame('direct object', $object->name);
    }

    public function testDomainObjectSupportsDynamicPropertySetAndMissingPropertyRead(): void
    {
        $id = $this->insertRow('dynamic properties', null);
        $object = (new SqliteFixtureObjectMapper())->find(SqliteFixtureObject::class, $id);

        $object->transient = 'in-memory';

        self::assertSame('in-memory', $object->transient);
        self::assertNull($object->notDefined);
    }

    public function testMapperRejectsFieldsOutsideAllowlistBeforeWriting(): void
    {
        $id = $this->insertRow('unchanged', null);
        $mapper = new SqliteFixtureObjectMapper();
        $object = $mapper->find(SqliteFixtureObject::class, $id);

        try {
            $mapper->update($object, ['description' => 'changed', 'unexpected' => 'value']);
            self::fail('Expected disallowed field to be rejected.');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString("Field 'unexpected' is not allowed", $exception->getMessage());
        }

        self::assertSame('unchanged', $this->readDescription($id));
    }

    public function testMapperChecksForChildrenAndDomainObjectCanBeDeleted(): void
    {
        $parentId = $this->insertRow('parent', null);
        $childId = $this->insertRow('child', null, $parentId);
        $mapper = new SqliteFixtureObjectMapper();

        self::assertSame($childId, (int) $mapper->checkForChildren($parentId)[0]['id']);

        $object = $mapper->find(SqliteFixtureObject::class, $childId);
        $object->delete();

        self::assertFalse($this->rowExists($childId));
    }

    public function testMapperDeleteRemovesItsCachedObject(): void
    {
        $id = $this->insertRow('cached delete', null);
        $mapper = new SqliteFixtureObjectMapper();
        $object = $mapper->find(SqliteFixtureObject::class, $id);

        $mapper->delete($object);

        self::assertFalse($this->rowExists($id));
        try {
            $mapper->find(SqliteFixtureObject::class, $id);
            self::fail('Deleted object must no longer be present in the mapper cache.');
        } catch (\Exception $exception) {
            self::assertStringContainsString('does not exist', $exception->getMessage());
        }
    }

    private function insertRow(string $description, ?string $classification, ?int $parentId = null): int
    {
        $statement = $this->db->prepare(
            'INSERT INTO test_objects (description, classification, parent_id) VALUES (:description, :classification, :parent_id)'
        );
        $statement->execute([
            ':description' => $description,
            ':classification' => $classification,
            ':parent_id' => $parentId,
        ]);

        return (int) $this->db->lastInsertId();
    }

    private function readDescription(int $id): ?string
    {
        $statement = $this->db->prepare('SELECT description FROM test_objects WHERE id = :id');
        $statement->execute([':id' => $id]);
        $description = $statement->fetchColumn();

        return $description === false ? null : (string) $description;
    }

    private function rowExists(int $id): bool
    {
        $statement = $this->db->prepare('SELECT 1 FROM test_objects WHERE id = :id');
        $statement->execute([':id' => $id]);

        return $statement->fetchColumn() !== false;
    }
}
