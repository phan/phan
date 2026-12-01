<?php
// Assigns non-null values to properties declared as nullable (6134_read.php reads them)
/**
 * @property ?string $magic
 */
class User6134 {
    public ?string $password = null;
    public function __get(string $name): mixed { return null; }
    public function __set(string $name, mixed $value): void {}
}
final class Setter6134 {
    public function set(User6134 $user, string $value): void {
        $user->magic = $value;
        $user->password = $value;
    }
}
