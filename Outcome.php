<?php

namespace dokuwiki\plugin\eniglore;

/**
 * An expected result other than success, for example a conflict
 *
 * The code word and the text are shown to the client, so they never contain internal details.
 */
class Outcome extends \RuntimeException
{
    /**
     * @param string $outcome The code word
     * @param string $text One sentence for the client
     * @param array|null $knowledge What the client may know about the page
     */
    public function __construct(string $outcome, protected string $text, protected ?array $knowledge = null)
    {
        parent::__construct($outcome);
    }

    public function toArray(): array
    {
        $result = ['outcome' => $this->getMessage(), 'message' => $this->text];
        if ($this->knowledge !== null) $result['knowledge'] = $this->knowledge;
        return $result;
    }
}
