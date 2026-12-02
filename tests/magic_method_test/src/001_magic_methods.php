<?php

/** A class whose calls the test plugin knows */
class MagicThing
{
    private function __construct(int $x)
    {
    }

    protected function hidden(): string
    {
        return '';
    }

    public static function make(): self
    {
        return new self(1);
    }

    /**
     * @param array<int,mixed> $arguments
     */
    public function __call(string $name, array $arguments): mixed
    {
        return null;
    }

    /**
     * @param array<int,mixed> $arguments
     */
    public static function __callStatic(string $name, array $arguments): mixed
    {
        return null;
    }
}

/** A class whose calls the test plugin does not know */
class OtherThing
{
    /**
     * @param array<int,mixed> $arguments
     */
    public function __call(string $name, array $arguments): mixed
    {
        return null;
    }
}

function magic_methods(MagicThing $thing, MagicThing|OtherThing $either): void
{
    // Missing, inaccessible and static calls: the plugin's method (int, no parameters)
    $missing = $thing->missing();                    '@phan-debug-var $missing';
    $hidden = $thing->hidden();                      '@phan-debug-var $hidden';
    $static = MagicThing::missingStatic();           '@phan-debug-var $static';
    $thing->missing('too many');
    // A union where the plugin does not know the method of one class: not used, for the type or the arguments
    $unknown = $either->missing('any');              '@phan-debug-var $unknown';
    // `new` is never sent to __call(): the constructor that is not accessible is still reported
    $new = new MagicThing(1);
}
