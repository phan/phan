<?php
// Statement-level `/** @var T $x */` doc comments (as read by PHPStan and Psalm)
namespace NS6059;

class File {}
class MarkdownFile extends File { public string $content = ''; }
class HtmlFile extends File { public string $html = ''; }

class Repo {
    /** @return File[] */
    public function findFilesByType(string $type): array { return $type ? [] : [new File()]; }
    public function one(): ?File { return null; }
    /** @return array<int,File> */
    public function pair(): array { return [new File(), new File()]; }
}

function before_assignment(Repo $repo): void {
    /** @var MarkdownFile[] $files */
    $files = $repo->findFilesByType('md');
    foreach ($files as $file) {
        echo $file->content;
    }
    /** @var MarkdownFile */
    $one = $repo->one();
    echo $one->content;
    /** @phpstan-var HtmlFile $h */
    $h = $repo->one();
    echo $h->html;
    /** @psalm-var HtmlFile $h2 */
    $h2 = $repo->one();
    echo $h2->html;
}

function before_foreach(Repo $repo): void {
    /** @var MarkdownFile $file */
    foreach ($repo->findFilesByType('md') as $file) {
        echo $file->content;
    }
    /**
     * @var non-empty-string $key
     * @var HtmlFile $value
     */
    foreach ($repo->findFilesByType('html') as $key => $value) {
        echo strlen($key), $value->html;
    }
    /** @var HtmlFile $a */
    foreach ([$repo->pair()] as [$a, $b]) {
        echo $a->html;
        echo $b->html;  // not annotated: File
    }
}

function before_list(Repo $repo): void {
    /**
     * @var MarkdownFile $first
     * @var HtmlFile $second
     */
    [$first, $second] = $repo->pair();
    echo $first->content, $second->html;
}

function before_other_statements(Repo $repo): string {
    $f = $repo->one();
    /** @var MarkdownFile $f */
    echo $f->content;
    $g = $repo->one();
    /** @var MarkdownFile $g */
    return
        $g->content;
}

/** @param list<string> $a */
function closure_in_statement(array $a): array {
    // PHP attaches this doc comment to the closure. It should not be reported as an unextractable closure annotation.
    /** @var list<non-empty-string> */
    $x = array_map(function (string $s): string { return $s . 'x'; }, $a);
    '@phan-debug-var $x';
    /** @var list<int> $y */
    $y = array_map(fn(string $s): int => strlen($s), $a);
    '@phan-debug-var $y';
    return [$x, $y];
}

function precedence(Repo $repo): void {
    /**
     * @phan-var HtmlFile $p
     * @var MarkdownFile $p
     */
    $p = $repo->one();
    echo $p->html;
    /**
     * @var MarkdownFile $q
     * @phpstan-var HtmlFile $q
     */
    $q = $repo->one();
    echo $q->html;
}

function several_comments(Repo $repo): void {
    $u = $repo->one();
    $v = $repo->one();
    /** @var MarkdownFile $u */
    // A line comment between the doc comments and the statement
    /** @var HtmlFile $v */
    echo $u->content, $v->html;
}

// Negative cases

function wrong_annotations(Repo $repo): void {
    /** @var MarkdownFile $m */
    $m = $repo->one();
    echo $m->html;  // still reported: MarkdownFile has no property html
    /** @var string $n */
    $n = 42;
    echo intdiv($n, 2);  // the annotated type is used, so this is reported
    /** @var MarkdownFile $undefined */
    echo $undefined->content;  // the annotation does not declare a variable inside of a function
}

function not_statement_comments(Repo $repo): void {
    $s = '/** @var MarkdownFile $t */'; $t = $repo->one();
    echo $s, $t->content;  // not annotated: the comment is in a string
    $w = $repo->one(); /** @var MarkdownFile $w */ echo $w->content;  // only doc comments that begin a line are read
    /** @var MarkdownFile $z */
    $other = $repo->one();
    echo $other->content;  // the annotation is for $z, not for $other
}

class WithProperty {
    /** @var int */
    public $count = 0;

    /** @var array<string,int> */
    public const MAP = ['a' => 1];

    public function method(): void {
        $this->count = 'x';  // the property doc comment is unaffected
        /** @param int $value */
        $f = function ($value) { return $value; };
        $f('x');
    }
}

/** @var File $globalFile */
$globalFile = (new Repo())->one();
/** @var MarkdownFile $globalFile2 */
echo $globalFile2->content;  // creates the variable in the global scope (e.g. for templates)
echo $globalFile->content;

function nameless_before_return(Repo $repo): MarkdownFile {
    $f = $repo->one();
    /** @var MarkdownFile */
    return $f;
}

function nameless_before_other_return(Repo $repo): MarkdownFile {
    /** @var MarkdownFile */
    return $repo->one();  // only a returned variable can be annotated
}
