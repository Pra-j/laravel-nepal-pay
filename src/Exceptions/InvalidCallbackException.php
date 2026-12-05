<?php

namespace NepalPay\Exceptions;

/**
 * A callback request was malformed, unsigned, or did not belong to the
 * payment in its URL.
 */
class InvalidCallbackException extends NepalPayException {}
