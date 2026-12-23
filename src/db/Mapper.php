<?php
/**
 * Mapper.php
 *
 * @package controllerframework\db
 * @version 1.0
 * @copyright (c) 2025, Dirk Van Meirvenne
 * @author Dirk Van Meirvenne <van.meirvenne.dirk at gmail.com>
 */
namespace controllerframework\db;

use controllerframework\audit\{AuditableItem, AuditableItemTrait};
use controllerframework\registry\{Request, Registry};

/**
 * Superclass for the 'specialized' Mappers. 1 specialized Mapper per underlying domain class
 *
 * @author Dirk Van Meirvenne <van.meirvenne.dirk at gmail.com>
 */
abstract class Mapper implements AuditableItem {
    use AuditableItemTrait;
    
    /**
     *
     * @var PDO PHP Database Object, connecting to the database of the application 
     */
    protected \PDO $db;
    
    /**
     *
     * @var ObjectMap Collection of objects already retrieved from database and instantiated as object 
     */
    protected ObjectMap $collection;
    
    /**
     * Constructor
     * 
     */
    public function __construct() {
        $reg = Registry::instance();
        $this->db = $reg->getDb();
        $this->collection = new ObjectMap();
    }
    
    /**
     * Returns a domain object on the basis of its database row id
     * 
     * @param string $classname Name of the class
     * @param int $id Database row id
     * @return DomainObject The object
     * @throws \Exception Exception thrown if the $id can not be found in the database
     */
    public function find(string $classname, int $id): DomainObject {
        $object = $this->collection->getObjectBy($id);
        if($object) {
            return $object;
        }
        $sql = $this->db->prepare("SELECT * FROM {$this->tablename()} WHERE id=?");
        $sql->execute([$id]);
        $row = $sql->fetch();
        $sql->closeCursor();
        
        if(! is_array($row)) {
            throw new \Exception("{$this->tablename()} with id $id does not exist.");
        }
        
        $object = $this->createObject($classname, $row);
        $this->collection->offsetSet($object, $row['id']);
        
        return $object;
    }
    
    /**
     * Returns a collection of objects for all rows in a table (note that 1 element of selection can be added)
     * 
     * @param string $classname Name of the class
     * @param string $selectclause Element of selection. Should be a valid SQL WHERE statement (e.g. "WHERE amount >100 ORDER DESC BY date")
     * @return ObjectMap of DomainObjects
     */
    public function findAll(string $classname, string $selectclause = ''): ObjectMap {
        $domainobjects = new ObjectMap();    
        $sql = $this->db->prepare("SELECT * FROM {$this->tablename()} ".$selectclause);
        $sql->execute();
        $result = $sql->fetchAll();
        $sql->closeCursor();

        foreach($result as $row) {
            $object = $this->doCreateObject($classname, $row);
            $domainobjects->offsetSet($object, $row['id']);
        }
        return $domainobjects;        
    }


    /**
     * Returns an object
     * 
     * @param string $classname Name of the class
     * @param array $row Named array with columnnames and values 
     * @return DomainObject
     */
    public function createObject(string $classname, array $row): DomainObject {
        return $this->doCreateObject($classname, $row);
    }
    
    /**
     * Inserts an object into the database
     * 
     * @param string $classname Name of the class
     * @param array $properties
     * @return DomainObject Returns the newly created Object in the database
     */
    public function insert(string $classname, array $properties): DomainObject {
        $this->db->exec("INSERT INTO {$this->tablename()} (`description`) VALUES ('TBD')");
        $newid = $this->db->lastInsertId();
        $newobject = $this->find($classname, $newid);
        $this->update($newobject, $properties);
        return $this->find($classname, $newid);
    }
    
    /**
     * Fields that are allowed for every DomainObject.
     * 
     * @return array List of fields that are allowed
     */
    protected function getAllowedFields(): array
    {
        return [
            'description',
            'classification',
            'parent_id',
        ];
    }

    /**
     * Check whether all fields in $updates are allowed.
     */
    protected function validateFields(array $updates): void
    {
        $allowedFields = $this->getAllowedFields();

        foreach ($updates as $field => $value) {
            if (!in_array($field, $allowedFields, true)) {
                throw new \InvalidArgumentException(
                    sprintf(
                        "Field '%s' is not allowed in %s.",
                        $field,
                        static::class
                    )
                );
            }
        }
    }

    /**
     * Updates the columns of the database row related to the $obj 
     * as given in the named array of columnnames and values
     * 
     * @param DomainObject $obj
     * @param array $updates Named array of columnnames and values
     * @return DomainObject Returns the updated Object in the database
     */
    public function update(DomainObject $obj, array $updates): DomainObject {
        // Validate ALL requested fields first
        $this->validateFields($updates);

        if (empty($updates)) {
            return $obj;
        }
        
        $this->collection->offsetUnset($obj);

        $sets = [];
        $params = [
            ':id' => $obj->getId()
        ];
        foreach ($updates as $field => $value) {
            $parameter = ':field_' . $field;

            $sets[] = "`$field` = $parameter";
            $params[$parameter] = $value;
        }

        $sql = "UPDATE `{$this->tablename()}`
                SET " . implode(', ', $sets) . "
                WHERE id = :id";

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
                    
        $classname = '\\'.(new \ReflectionClass(get_called_class()))->getName();
        $classname = str_replace("Mapper", "",$classname);
        $updatedObj = $this->find($classname, $obj->getId());
        $this->collection->offsetSet($updatedObj, $obj->getId());
        return $updatedObj;
    }
    
    /**
     * Deletes the row of the related $obj in the database
     * 
     * @param DomainObject $obj
     */
    public function delete(DomainObject $obj): void {
        $this->collection->offsetUnset($obj);
        $id = $obj->getId();

        if ($id === null) {
            throw new \InvalidArgumentException(
                'Cannot delete a DomainObject without an id.'
            );
        }

        $sql = sprintf(
            "DELETE FROM `%s` WHERE id = :id",
            $this->tablename()
        );

        $stmt = $this->db->prepare($sql);

        $stmt->execute([
            ':id' => $id
        ]);    
        
    }
    
    /**
     * Checks whether the object id is somewhere used as a parent_id in other rows.
     * 
     * @param int $id
     * @return array Array of rows where the id is used as parent_id
     */
    public function checkForChildren(int $id): array {
        $sql = $this->db->prepare("SELECT * FROM {$this->tablename()} WHERE parent_id = ?");
        $sql->execute([$id]);
        $result = $sql->fetchAll();
        $sql->closeCursor();
        
        return $result;
    }
    
    /**
     * Returns the name of the associated table name in the specialized subclass
     * 
     * @return string Name of the associated table
     */
    abstract protected function tablename(): string;
    
    /**
     * Returns the specialized DomainObject in the specialized subclass
     * 
     * @param string $classname Name of the class
     * @param array $row Named array of columnnames and values
     * @return DomainObject Subclass of DomainObject
     */
    abstract protected function doCreateObject(string $classname, array $row): DomainObject;
    
}
