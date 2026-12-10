<?php

namespace MatDave\ActivityPub\Tests\Support\Fakes;

class FakeCountStatement
{
    public function execute()
    {
        return true;
    }

    public function fetch($mode = null)
    {
        return false;
    }

    public function fetchColumn()
    {
        return 0;
    }
}
