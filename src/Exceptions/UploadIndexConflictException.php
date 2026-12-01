<?php

namespace BeeCoded\EFactura\Exceptions;

/** A different invoice of the same issuer already owns the supplied ANAF reference. */
class UploadIndexConflictException extends \InvalidArgumentException {}
