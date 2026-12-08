<?php

namespace BrowserDriver\Dusk\Remote;

use BrowserDriver\Page;

class Navigation
{
    public function __construct(protected Page $page)
    {
        //
    }

    public function to($url)
    {
        $this->page->goto($url);

        return $this;
    }

    public function back()
    {
        $this->page->back();

        return $this;
    }

    public function forward()
    {
        $this->page->forward();

        return $this;
    }

    public function refresh()
    {
        $this->page->goto($this->page->url());

        return $this;
    }
}
