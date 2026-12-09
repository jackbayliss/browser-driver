<?php

namespace Tests\Browser\Components;

use Laravel\Dusk\Browser;
use Laravel\Dusk\Component;

class Late extends Component
{
    public function selector(): string
    {
        return '#late';
    }

    public function assert(Browser $browser): void
    {
        $browser->assertVisible($this->selector());
    }

    /**
     * @return array<string, string>
     */
    public function elements(): array
    {
        return [
            '@button' => '#late-button',
        ];
    }
}
