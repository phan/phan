<?php

// in_array() with $this in an enum
enum Suit6020 {
    case Hearts;
    case Spades;

    public function isRed(): bool {
        return in_array($this, [self::Hearts], true);
    }

    public function isKnown(): bool {
        return in_array($this, self::cases(), true);
    }

    public function isString(): bool {
        return in_array($this, ['a', 'b'], true);  // still reported
    }
}

// str_pad() takes a string and an int, so the order can't be wrong
function pad6020(int $len, int $width): string {
    return str_pad('', $len, chr(0x36)) . str_pad('Header', $width);
}

// A constant guarded by defined()
function half6020(): int {
    if (defined('SOME_CONST_6020')) {
        return intdiv(\SOME_CONST_6020, 2);
    }
    return \SOME_CONST_6020;  // still reported
}

// DOMNodeList and DOMNamedNodeMap support $list[0]
function dom6020(DOMNodeList $l, DOMNamedNodeMap $m, stdClass $o): void {
    echo $l[0]->nodeValue, $m[0]->nodeValue;
    $item = $m[1];
    '@phan-debug-var $item';
    echo $item?->nodeName;
    echo $o[0];  // still reported
}
