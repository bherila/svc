<?php

namespace Tests\Unit\Projects;

use App\Support\Projects\ProjectName;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ProjectName::class)]
final class ProjectNameTest extends TestCase
{
    public function test_the_first_title_that_says_anything_names_the_project(): void
    {
        $this->assertSame('Proposal title', ProjectName::firstOf(' Proposal title ', 'Request title'));
        $this->assertSame('Request title', ProjectName::firstOf('  ', ' Request title '));
        $this->assertSame('New project', ProjectName::firstOf('', ' '));
    }

    public function test_a_taken_title_is_numbered(): void
    {
        $this->assertSame('Portal', ProjectName::candidate(' Portal ', 1));
        $this->assertSame('Portal (2)', ProjectName::candidate('Portal', 2));
        $this->assertSame('Portal (12)', ProjectName::candidate(' Portal ', 12));
    }

    public function test_a_long_title_is_cut_to_fit_with_its_number_whole(): void
    {
        $exact = str_repeat('é', 160);
        $this->assertSame($exact, ProjectName::candidate($exact, 1));
        $this->assertSame($exact, ProjectName::candidate($exact.'x', 1));
        $this->assertSame(str_repeat('é', 156).' (2)', ProjectName::candidate($exact, 2));
        // Cut at a space, the name keeps one space before its number and none at its end.
        $this->assertSame(str_repeat('a', 155).' (2)', ProjectName::candidate(str_repeat('a', 155).' tail of the title', 2));
        $this->assertSame(str_repeat('a', 159), ProjectName::candidate(str_repeat('a', 159).' tail', 1));
    }
}
