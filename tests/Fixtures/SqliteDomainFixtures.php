<?php

declare(strict_types=1);

namespace model {

    use controllerframework\db\DomainObject;
    use controllerframework\db\Mapper;
    use controllerframework\members\Member as FrameworkMember;

    final class SqliteFixtureObject extends DomainObject
    {
        public static function getInstance(array $row): DomainObject
        {
            $object = new self((int) $row['id']);
            $object->initProperties($row);

            return $object;
        }
    }

    final class SqliteFixtureObjectMapper extends Mapper
    {
        protected function tablename(): string
        {
            return 'test_objects';
        }

        protected function doCreateObject(string $classname, array $row): DomainObject
        {
            return SqliteFixtureObject::getInstance($row);
        }

        protected function getAllowedFields(): array
        {
            return array_merge(parent::getAllowedFields(), ['name']);
        }
    }

    final class Member extends FrameworkMember
    {
        public static array $attributes = [
            'name' => 'Test',
            'lastname' => 'User',
            'active' => 1,
            'role' => 'A',
        ];

        public static function getInstance(array $row): FrameworkMember
        {
            $member = new self((int) $row['id']);
            $member->initProperties($row);

            return $member;
        }

        public static function find(int $id): DomainObject
        {
            $member = new self($id);
            $member->initProperties([
                'id' => $id,
                ...self::$attributes,
            ]);

            return $member;
        }

        public function initiatePassword(string $pwd = ''): string
        {
            return $pwd;
        }
    }

    final class MemberMapper extends \controllerframework\members\MemberMapper
    {
    }
}
