<?php

namespace App\Services\Requests;

use App\Models\Workspace;
use App\Support\WorkspaceClock;
use Carbon\CarbonImmutable;

/**
 * The bounds a request form is held to, sent to the page and enforced by the
 * validation rules from the same object, so the two cannot disagree.
 *
 * `needed_by` runs from yesterday in the workspace's calendar - a client a
 * timezone behind is still choosing "today" - to five years out. An edit keeps
 * a date already stored, even one now in the past, so correcting the title of
 * an old request does not demand a new deadline.
 */
final readonly class RequestFormLimits
{
    public const int TITLE_MAX = 200;

    public const int BODY_MAX = 20000;

    public const int MESSAGE_MAX = 5000;

    public const int NEEDED_BY_YEARS = 5;

    private function __construct(
        public CarbonImmutable $neededByMin,
        public CarbonImmutable $neededByMax,
    ) {}

    public static function for(Workspace $workspace, ?CarbonImmutable $stored = null, WorkspaceClock $clock = new WorkspaceClock): self
    {
        $today = $clock->today($workspace);
        $min = $today->subDay();
        if ($stored !== null && $stored->lessThan($min)) {
            $min = $stored->startOfDay();
        }

        return new self($min, $today->addYears(self::NEEDED_BY_YEARS));
    }

    /**
     * @return array{title_max: int, body_max: int, message_max: int, needed_by_min: string, needed_by_max: string}
     */
    public function toArray(): array
    {
        return [
            'title_max' => self::TITLE_MAX,
            'body_max' => self::BODY_MAX,
            'message_max' => self::MESSAGE_MAX,
            'needed_by_min' => $this->neededByMin->toDateString(),
            'needed_by_max' => $this->neededByMax->toDateString(),
        ];
    }
}
