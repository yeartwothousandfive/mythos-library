<?php

use Mythos\Core\Icons;

?>
<section class="lock-card">
    <div class="lock-header">
        <div class="brand-monogram" aria-hidden="true"><?= Icons::brandMark() ?></div>
        <h1 class="lock-title">Something Went Wrong</h1>
        <p class="lock-subtitle">Mythos Library encountered an unexpected error while processing your request.</p>
    </div>

    <?php if (!empty($debugMessage)): ?>
        <div class="alert alert-error" role="alert">
            <strong>Local debug detail:</strong> <?= $e($debugMessage) ?>
        </div>
    <?php endif; ?>

    <?php if (!empty($requestId)): ?>
        <p class="muted-text">Reference ID: <code><?= $e((string) $requestId) ?></code></p>
    <?php endif; ?>

    <a href="/" class="btn btn-primary btn-full">Back to Lock Screen</a>
</section>
