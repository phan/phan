<?php
final class Reflector6109 {
    private readonly \ReflectionClass $reflectionClass;
    private readonly string $name;
    public function __construct(string $name) {
        $this->reflectionClass = new \ReflectionClass($name);
        $this->name = $name;
    }
    /** @return array{name:string} */
    public function __serialize(): array { return ['name' => $this->reflectionClass->getName()]; }
    /** @param array{name:string} $data */
    public function __unserialize(array $data): void {
        $this->reflectionClass = new \ReflectionClass($data['name']);
        $this->name = $data['name'];
    }
    public function __wakeup(): void {
        $this->name = 'x';  // still reported: the properties are restored before __wakeup() is called
    }
    public function rename(string $name): void {
        $this->name = $name;  // still reported
    }
    public function getName(): string { return $this->name; }
}
