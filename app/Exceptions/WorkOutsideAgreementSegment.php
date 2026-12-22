<?php

namespace App\Exceptions;

use DomainException;

/**
 * A draft of an agreement charges work another agreement of the client bills,
 * so it is not issued: ordinary work outside its segment - dated on or after
 * the day a successor for the same scope took over, or before the day this
 * agreement took over from a predecessor - or, where a company-wide agreement
 * and a project's own meet, work the other of the two bills (#819).
 *
 * Generation leaves that work to the other agreement, but a draft generated
 * before the handover was recorded - a successor or predecessor added later,
 * a backdated termination, or a project given its own agreement - still carries
 * what it selected then. Regenerating the draft prices it from the corrected
 * history, and the other agreement's own invoices bill that work at its terms.
 *
 * A `DomainException`, so the website reports it as a validation message, the
 * API as a 422 carrying {@see CODE} in its `code` field, and MCP as a tool
 * error naming the same code. Nothing is written before it is thrown.
 */
final class WorkOutsideAgreementSegment extends DomainException implements CodedRefusal
{
    public const string CODE = 'work_outside_agreement_segment';

    /** @param  string  $outside  when the work is, e.g. "from 2026-05-16, when a successor agreement took over" */
    public function __construct(string $outside, string $remedy = 'Regenerate the draft, then issue it.')
    {
        parent::__construct(sprintf('This draft charges work dated %s. %s', $outside, $remedy));
    }

    /**
     * @param  string  $day  `Y-m-d`, when the work was done, completed or spent
     * @param  bool  $boughtDown  a buy-down took it, whose lines regeneration keeps
     */
    public static function billedByAnotherAgreement(string $day, bool $boughtDown): self
    {
        return new self("{$day}, which another agreement of this client bills", $boughtDown
            ? 'Discard the draft; the work can then be bought down on that agreement.'
            : 'Regenerate the draft, then issue it.');
    }

    public function refusalCode(): string
    {
        return self::CODE;
    }
}
