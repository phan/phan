<?php

namespace NS340;

// In the body of a trait, a member that the trait lacks and that every class using the trait has
// is a reference to the member of each using class, and only to those.
trait HostTrait340
{
    public function useHostMembers340(): void
    {
        $this->hostPrivateMethod340();
        static::hostStaticMethod340();
        $this->hostWrittenProp340 = 2;
        $this->hostCounter340 = \max(1, $this->hostCounter340);
        self::$hostStaticProp340 = $this->hostReadProp340;
        echo self::$hostStaticProp340, self::HOST_CONST_340;
    }
}

class FirstHost340
{
    use HostTrait340;

    public $hostReadProp340 = 1;
    public $hostWrittenProp340;
    public $hostCounter340 = 0;
    public static $hostStaticProp340 = 0;
    const HOST_CONST_340 = 3;

    private function hostPrivateMethod340(): void
    {
        echo __METHOD__;
    }

    protected static function hostStaticMethod340(): void
    {
        echo __METHOD__;
    }

    // Nobody uses this one
    public function hostUnusedMethod340(): void
    {
        echo __METHOD__;
    }
}

class SecondHost340
{
    use HostTrait340;

    protected $hostReadProp340 = 1;
    protected $hostWrittenProp340;
    protected $hostCounter340 = 0;
    protected static $hostStaticProp340 = 0;
    protected const HOST_CONST_340 = 4;

    protected function hostPrivateMethod340(): void
    {
        echo __METHOD__;
    }

    public static function hostStaticMethod340(): void
    {
        echo __METHOD__;
    }
}

// Same names, nobody calls them: they are still unreferenced.
class Unrelated340
{
    public function hostPrivateMethod340(): void
    {
        echo __METHOD__;
    }

    public static function hostStaticMethod340(): void
    {
        echo __METHOD__;
    }
}

// A member handled by __call: nothing more to reference.
trait MagicTrait340
{
    public function useMagic340(): void
    {
        $this->magicOnly340();
    }
}

class MagicHost340
{
    use MagicTrait340;

    /** @param list<mixed> $args */
    public function __call(string $name, array $args): void
    {
        echo $name, \count($args);
    }
}

class UnrelatedMagic340
{
    public function magicOnly340(): void
    {
        echo __METHOD__;
    }
}

(new FirstHost340())->useHostMembers340();
(new SecondHost340())->useHostMembers340();
(new MagicHost340())->useMagic340();
\var_dump(new Unrelated340(), new UnrelatedMagic340());

// A static property of the using class passed by reference from the trait is written: not read-only.
trait ByRefTrait340
{
    public static function sorted340(): int
    {
        \sort(self::$byRefItems340);
        return \count(self::$byRefItems340);
    }
}

class ByRefHost340
{
    use ByRefTrait340;

    /** @var list<int> */
    public static $byRefItems340 = [3, 1];
}
echo ByRefHost340::sorted340();

// A class that is only referenced from the body of its own trait is still unreferenced.
trait OnlyOwnTrait340
{
    public function sum340(): void
    {
        echo $this->ownProp340, self::OWN_CONST_340, $this->ownMethod340();
    }
}

class UnusedHost340
{
    use OnlyOwnTrait340;

    /** @var int */
    public $ownProp340 = 1;
    public const OWN_CONST_340 = 2;

    public function ownMethod340(): int
    {
        return 3;
    }
}

// The same through a trait that uses the trait.
trait InnerTrait340
{
    public function inner340(): void
    {
        echo self::NESTED_CONST_340;
    }
}

trait OuterTrait340
{
    use InnerTrait340;
}

class UnusedNestedHost340
{
    use OuterTrait340;

    public const NESTED_CONST_340 = 2;
}
