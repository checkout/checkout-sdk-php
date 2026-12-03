<?php

namespace Checkout\Tests;

/**
 * A key given as an object: its text gets a line break after the given number of reads.
 */
class ErrorHandlingStringableKey
{
    private $text;
    private $cleanReads;
    private $reads = 0;

    /**
     * @param string $text
     * @param int $cleanReads reads that return $text alone; 0 returns $text on every read
     */
    public function __construct($text, $cleanReads)
    {
        $this->text = $text;
        $this->cleanReads = $cleanReads;
    }

    public function __toString()
    {
        $clean = $this->cleanReads === 0 || $this->reads++ < $this->cleanReads;
        return $this->text . ($clean ? "" : "\r\nX: y");
    }
}
