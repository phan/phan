<?php
class Writer335 {
    public function endElement(): void {
        echo "</a>";
    }
    public static function flush(): void {
        echo "\n";
    }
}

function test335(Writer335 $w, ?Writer335 $maybe, int $pos): int {
    ++$pos;
    ++$pos;
    $pos--;
    $pos--;
    $pos += 2;
    $pos += 2;
    $w->endElement();
    $w->endElement();
    $maybe?->endElement();
    $maybe?->endElement();
    Writer335::flush();
    Writer335::flush();
    ob_flush();
    ob_flush();
    $other = $pos * 2;
    $other = $pos * 2;  // still reported
    return $other;
}
test335(new Writer335(), null, 1);
