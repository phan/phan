<?php
declare(strict_types=1);

namespace NS6221;

interface Nudge {
    public function getIconUrl(): string;
}

trait ListingDefault {
    public function getIconUrl(?string $icon_url = null): string {
        return $icon_url ?? 'x';
    }
    public static function make(int $x): int {
        return $x;
    }
    final public function label(int $x): string {
        return (string)$x;
    }
}

// Not reported: a method declared in a trait replaces a non-abstract method of a trait it uses,
// PHP does not check the signatures (or static, or the return type).
trait CartDefault {
    use ListingDefault;
    public function getIconUrl(): string {
        return '';
    }
    public function make(): string {
        return '';
    }
    // Still reported: PhanAccessOverridesFinalMethodInTrait (PHP allows this)
    public function label(): string {
        return '';
    }
}

class CartNudge implements Nudge {
    use CartDefault;
}

// Not reported: a method declared in a class replaces a method of a trait it uses.
class ListingNudge implements Nudge {
    use ListingDefault;
    public function getIconUrl(): string {
        return '';
    }
}

trait AbstractDefault {
    abstract public function getIconUrl(int $x): string;
}

// Still reported: PHP checks the signature against an abstract trait method.
trait AbstractImpl {
    use AbstractDefault;
    public function getIconUrl(): string {
        return '';
    }
}

class AbstractNudge implements Nudge {
    use AbstractImpl;
}

trait ParentDefault {
    public function getIconUrl(int $x): string {
        return (string)$x;
    }
}

class ParentNudge {
    use ParentDefault;
}

trait ChildDefault {
    public function getIconUrl(): string {
        return '';
    }
}

// Still reported: the method from ChildDefault overrides ParentNudge::getIconUrl() (from a trait).
class ChildNudge extends ParentNudge {
    use ChildDefault;
}

echo (new CartNudge())->getIconUrl(), (new ListingNudge())->getIconUrl(), (new ChildNudge())->getIconUrl();
