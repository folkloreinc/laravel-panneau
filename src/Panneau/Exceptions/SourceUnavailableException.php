<?php

namespace Panneau\Exceptions;

use RuntimeException;
use Throwable;

/**
 * A source of data doesn't answer right now, such as an analytics store that is down: a `503`
 * problem, "A source of data is unavailable for now." (panneau-js decision 0123). The page of an
 * item then says once that its numbers are unavailable for now, instead of hiding its widgets as
 * refused or drawing an error in each.
 *
 * Throw it from the data of a widget (`Widget::using()`, `WidgetData::data()`), or from a
 * repository's `find()` or `findHeader()` while the page of an item reads it. Its message is
 * not sent to the client, outside debug mode.
 */
final class SourceUnavailableException extends RuntimeException
{
    public function __construct(string $message = 'A source of data is unavailable.', ?Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
