<?php

namespace App\Services\File;

use RuntimeException;

/** Recusa de negócio do módulo de Anexos. A mensagem vai para a tela como está (400). */
class AttachmentException extends RuntimeException {}
