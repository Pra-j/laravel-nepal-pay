<?php

namespace NepalPay\Exceptions;

/**
 * The gateway could not be reached, rejected a request, or answered with
 * something we refuse to trust. Messages never contain secrets or raw
 * response bodies.
 */
class GatewayException extends NepalPayException {}
