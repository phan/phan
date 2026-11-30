<?php

namespace NS6076;

use NS6076\Other\Statuses;

// `key-of<Foo::MAP>` and `value-of<Foo::MAP>` of a class constant: the value of the constant is not known while doc comments are parsed,
// so these are any key (`int|string`) and any value. The class is referred to, which counts for its `use` statement.
class Post {
    const STATUSES = ['draft', 'published'];
    const LABELS = ['draft' => 'Draft', 'published' => 'Published'];

    /**
     * @param key-of<self::LABELS> $key
     * @param value-of<self::STATUSES> $status
     * @param key-of<Post::LABELS>|null $maybe_key
     * @param key-of<Statuses::ALL> $imported
     * @param key-of<array{a: int, b: string}> $shape_key
     * @param value-of<array{a: int, b: string}> $shape_value
     */
    public function set($key, $status, $maybe_key, $imported, $shape_key, $shape_value): void {
        '@phan-debug-var $key, $status, $maybe_key, $imported, $shape_key, $shape_value';
    }
}

function test(Post $post): void {
    $post->set('draft', 'draft', null, 0, 'a', 1);
    $post->set(new \stdClass(), 'draft', null, 0, 'c', 1.5);  // reported: not a key, and not one of the keys and values of the shape
}

// The classes in the type arguments of a pseudo-type that is read as a wider type count for their `use` statements.
// (not a template type: a `use` statement for a class with the name of a template type of the comment is still counted as before)
namespace NS6076\Models;

class User {}
class Team {}

namespace NS6076\Uses;

use NS6076\Models\User;
use NS6076\Models\Team;
use NS6076\Models\Post;

/**
 * @param properties-of<User> $properties
 * @param model-property<Team> $property
 */
function uses(array $properties, string $property): void {}
