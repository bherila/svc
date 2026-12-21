<?php

namespace App\Support\Projects;

/** The name of a project SVC creates itself, where nobody is there to choose another. Database-free. */
final class ProjectName
{
    /** The longest name the project forms and the API accept. */
    public const int MAX = 160;

    /** The first of these titles that says anything. */
    public static function firstOf(string ...$titles): string
    {
        foreach ($titles as $title) {
            if (trim($title) !== '') {
                return trim($title);
            }
        }

        return 'New project';
    }

    /**
     * The nth name to try for a title, since a client's project names are
     * unique: the title itself, then "Title (2)", "Title (3)" and so on, each
     * cut to fit {@see self::MAX} with its number whole.
     */
    public static function candidate(string $title, int $attempt): string
    {
        $suffix = $attempt === 1 ? '' : " ({$attempt})";

        return rtrim(mb_substr(trim($title), 0, self::MAX - strlen($suffix))).$suffix;
    }
}
