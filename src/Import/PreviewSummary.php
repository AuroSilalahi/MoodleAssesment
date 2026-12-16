<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

final class PreviewSummary
{
    /**
     * @param array<string, int> $actions
     * @param array<string, int> $reasons
     */
    private function __construct(
        public readonly int $rows,
        public readonly array $actions,
        public readonly array $reasons,
    ) {
    }

    /** @param iterable<PlannedRow> $plan */
    public static function fromPlan(iterable $plan): self
    {
        $rows = 0;
        $actions = array_fill_keys(array_map(static fn (Action $a): string => $a->value, Action::cases()), 0);
        $reasons = array_fill_keys(array_map(static fn (Reason $r): string => $r->value, Reason::cases()), 0);

        foreach ($plan as $planned) {
            $rows++;
            $actions[$planned->outcome->action->value]++;
            $reasons[$planned->outcome->reason->value]++;
        }

        return new self($rows, $actions, $reasons);
    }

    /** @return array{rows: int, actions: array<string, int>, reasons: array<string, int>} */
    public function toArray(): array
    {
        return ['rows' => $this->rows, 'actions' => $this->actions, 'reasons' => $this->reasons];
    }
}
