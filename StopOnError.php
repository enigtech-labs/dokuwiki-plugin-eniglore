<?php

namespace dokuwiki\plugin\eniglore;

use splitbrain\phpcli\CLI;
use splitbrain\phpcli\Options;

/**
 * A logger for AIChat that turns its first error into an exception
 *
 * AIChat only logs when it cannot embed a passage, and goes on without it.
 */
class StopOnError extends CLI
{
    /**
     * The parent is made for the command line: its constructor reads the arguments, and its properties
     * need two constants that PHP does not have in a web request. They are defined for its namespace only.
     */
    public static function create(): self
    {
        foreach (['STDOUT', 'STDERR'] as $name) {
            $local = 'splitbrain\\phpcli\\' . $name;
            if (!defined($name) && !defined($local)) define($local, null);
        }
        return new self();
    }

    protected function __construct()
    {
    }

    /** @inheritdoc */
    protected function logMessage($level, $message, array $context = [])
    {
        if ($level === 'error') throw new \RuntimeException($this->interpolate($message, $context));
    }

    /** @inheritdoc */
    protected function setup(Options $options)
    {
    }

    /** @inheritdoc */
    protected function main(Options $options)
    {
    }
}
