<?php

namespace NfseNacional\Exceptions;

use RuntimeException;

/**
 * Falha técnica na comunicação com o Sistema Nacional NFS-e (rede, 5xx,
 * certificado, payload corrompido). Erros desta natureza são reprocessáveis.
 */
class NfseException extends RuntimeException {}
