<?php
namespace QuickStaticProperty;

// The classes for static_property_after_call.php: their file is parsed again to find what their methods write.

final class Item {
    public ?string $id = null;

    public function clear(): void {
        $this->id = null;
    }

    public function setId(string $id): void {
        $this->id = $id;
    }
}

class HolderBase {
    public static ?Item $item = null;

    protected static function clearInBase(): void {
        self::$item->id = null;
    }
}

final class Other {
    public static function clearItemOfHolder(): void {
        Holder::$item->id = null;
    }
}
