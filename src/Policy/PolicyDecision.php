<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Policy;

final readonly class PolicyDecision
{
    /**
     * @param  string  $rule  Name of the rule that decided, for the audit log. It is never sent to the caller.
     * @param  list<string>  $approvers  Who may answer, when the verdict is AskPerson.
     */
    public function __construct(public Verdict $verdict, public string $rule, public array $approvers = []) {}

    public static function allow(string $rule): self
    {
        return new self(Verdict::Allow, $rule);
    }

    public static function deny(string $rule): self
    {
        return new self(Verdict::Deny, $rule);
    }

    /** @param list<string> $approvers */
    public static function askPerson(string $rule, array $approvers = []): self
    {
        return new self(Verdict::AskPerson, $rule, $approvers);
    }
}
