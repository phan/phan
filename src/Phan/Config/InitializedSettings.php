<?php

declare(strict_types=1);

namespace Phan\Config;

/**
 * This class is used by `phan --init`
 * as a representation of the data to use to create a phan config for a composer project.
 * @phan-immutable
 */
class InitializedSettings
{
    /** @var array<string,mixed> the values for setting names*/
    public $settings;

    /** @var array<string,list<string>> comments for settings */
    public $comment_lines;

    /** @var int the init-level CLI option used to generate the settings. Smaller numbers mean a stricter config. */
    public $init_level;

    /** @var list<string> the lines of the summary that phan --init prints after writing the config */
    public $summary_lines;

    /** @var list<string> the alternatives that the regex of 'exclude_file_regex' consists of (written on separate lines) */
    public $exclude_file_regex_parts;

    /**
     * @param array<string,mixed> $data
     * @param array<string,list<string>> $comment_lines
     * @param list<string> $summary_lines
     * @param list<string> $exclude_file_regex_parts
     */
    public function __construct(
        array $data,
        array $comment_lines,
        int $init_level,
        array $summary_lines = [],
        array $exclude_file_regex_parts = []
    ) {
        $this->settings = $data;
        $this->comment_lines = $comment_lines;
        $this->init_level = $init_level;
        $this->summary_lines = $summary_lines;
        $this->exclude_file_regex_parts = $exclude_file_regex_parts;
    }
}
