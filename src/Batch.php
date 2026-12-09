<?php

namespace BrowserDriver;

class Batch
{
    /**
     * The steps, in order.
     */
    protected array $steps = [];

    /**
     * Click the element (a synthetic click, dispatched in the page).
     */
    public function click(string $selector): static
    {
        return $this->step('click', ['selector' => $selector]);
    }

    /**
     * Set the field's value (synthetic input, dispatched in the page).
     */
    public function fill(string $selector, string $text): static
    {
        return $this->step('fill', ['selector' => $selector, 'text' => $text]);
    }

    public function expectText(string $selector, string $text): static
    {
        return $this->step('expect_text', ['selector' => $selector, 'text' => $text]);
    }

    public function expectContains(string $selector, string $text): static
    {
        return $this->step('expect_contains', ['selector' => $selector, 'text' => $text]);
    }

    public function expectCount(string $selector, int $count): static
    {
        return $this->step('expect_count', ['selector' => $selector, 'count' => $count]);
    }

    public function expectVisible(string $selector): static
    {
        return $this->step('expect_visible', ['selector' => $selector]);
    }

    public function expectGone(string $selector): static
    {
        return $this->step('expect_gone', ['selector' => $selector]);
    }

    /**
     * Get the steps as the daemon expects them.
     */
    public function toArray(): array
    {
        return $this->steps;
    }

    protected function step(string $op, array $arguments): static
    {
        $this->steps[] = ['op' => $op] + $arguments;

        return $this;
    }
}
