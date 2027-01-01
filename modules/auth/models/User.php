<?php
/**
 * @author Artur Kyryliuk <mail@artur.work>
 */

namespace Auth\Models;

abstract class User extends \BaseModel
{
    const SESSION_ROLES = 'roles';
    const SESSION_ID = 'id';
    const ROLE_BANNED = 'banned';
    const ROLE_USER = 'user';
    const ROLE_ADMIN = 'admin';
    // The number is also part of the translated message in passwordError().
    const PASSWORD_MIN_LENGTH = 6;
    const MYSQL_DUPLICATE_ENTRY = 1062;

    protected $_int = ['id'];
    protected $_bool = ['is_banned', 'is_test', 'is_admin'];
    protected $_string = ['email', 'fullname', 'password', 'token'];

    public ?int $id = null;
    public string $email;
    public string $fullname;
    public ?string $password;
    public string $token;
    /** @var bool */
    public $isBanned;
    /** @var bool */
    public $isTest;
    /** @var bool */
    public $isAdmin;

    abstract public function initialize();

    public function getRoles()
    {
        $roles = [];
        if ($this->isBanned) {
            $roles[] = self::ROLE_BANNED;
        } else {
            $roles[] = self::ROLE_USER;
            if ($this->isAdmin) {
                $roles[] = self::ROLE_ADMIN;
            }
        }
        return $roles;
    }

    /**
     * @param mixed $password as typed: the "string" filter turns "<" into "&lt;" and would change the length
     * @return string|null what is wrong with it
     */
    public static function passwordError($password): ?string
    {
        $length = is_string($password) ? mb_strlen($password) : 0;
        return $length < self::PASSWORD_MIN_LENGTH
            ? sprintf(__('Password containing %s symbols is easy to hack. Should be at least 6.'), $length)
            : null;
    }

    /**
     * The e-mail is the only unique column besides the id.
     */
    public static function isEmailTakenError(\PDOException $e): bool
    {
        return ($e->errorInfo[1] ?? null) === self::MYSQL_DUPLICATE_ENTRY;
    }
}
