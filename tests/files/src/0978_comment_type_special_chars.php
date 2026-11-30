<?php

// Special characters in string literals in doc comment types (#4814, #2597).
// Phan writes the characters that its type regexes do not accept as `\xNN` before parsing the comment.

namespace NS978;

/**
 * @phan-param '<3' $h
 */
function takesHeart( $h ) {
    '@phan-debug-var $h';
}

/**
 * @phan-return ':-['|':-]'
 */
function returnsEmoticon() {
    return rand() ? ':-[' : ':-]';
}
$emoticon = returnsEmoticon();
'@phan-debug-var $emoticon';

/**
 * @phan-param '>'|'<'|'!='|'='|'>='|'<=' $op
 */
function takesOperator( $op ) {
    '@phan-debug-var $op';
}

/**
 * @phan-param array{0:':-)'|':-]',1:'<3',2:'([{<>}])',3:'foo,bar'} $arr
 */
function takesArrayWithMultipleSpecialChars( $arr ) {
    '@phan-debug-var $arr';
}
