<?php

use Mythos\Core\Icons;

?>
<section class="lock-card" aria-labelledby="lock-heading">
    <div class="lock-header">
        <div class="brand-monogram" aria-hidden="true"><?= Icons::brandMark() ?></div>
        <h1 id="lock-heading" class="brand-wordmark">
            <span class="brand-wordmark-title">Mythos</span>
            <span class="brand-wordmark-sub">Library</span>
        </h1>
        <p class="lock-subtitle">Private personal archive. Enter your 6-digit PIN to unlock.</p>
    </div>

    <?php if (!empty($wasAutoLocked) && empty($errorMessage)): ?>
        <div class="alert alert-info" role="status">
            <?php if (($autoLockReason ?? null) === 'idle'): ?>
                Library locked automatically after a period of inactivity.
            <?php else: ?>
                Library locked automatically when the tab was closed or switched.
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <?php if (!$pinConfigured): ?>
        <div class="alert alert-warning" role="alert">
            <?php if (!empty($isProduction)): ?>
                <strong>Library offline:</strong> Authentication is not configured on this server.
            <?php else: ?>
                <strong>Setup required:</strong> <code>PIN_HASH_B64</code> is not configured yet.
                Run <code>php bin/hash-pin.php</code> and add the generated value to your environment variables.
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <?php if (!empty($errorMessage)): ?>
        <div class="alert alert-error" role="alert">
            <?= $e($errorMessage) ?>
        </div>
    <?php endif; ?>

    <?php if ($lockedSeconds > 0): ?>
        <div class="alert alert-error" role="alert" id="lockout-banner" data-lockout-seconds="<?= $e((string) $lockedSeconds) ?>">
            Access temporarily locked. Try again in <strong id="lockout-timer"><?= $e((string) $lockedSeconds) ?>s</strong>.
        </div>
    <?php endif; ?>

    <form method="post" action="/login" id="pin-form" class="pin-form" autocomplete="off" novalidate>
        <input type="hidden" name="_csrf" value="<?= $e($csrfToken) ?>">
        <input type="hidden" name="next" value="<?= $e($nextPath) ?>">
        <div class="sr-only" aria-hidden="true">
            <label for="hp-website">Website</label>
            <input type="text" id="hp-website" name="website_url" value="" tabindex="-1" autocomplete="new-password">
        </div>

        <label for="pin-input" class="sr-only">6-digit PIN</label>
        <input
            type="password"
            id="pin-input"
            name="pin"
            class="pin-input-hidden"
            inputmode="numeric"
            pattern="[0-9]{6}"
            minlength="6"
            maxlength="6"
            autocomplete="off"
            aria-label="Enter 6-digit PIN"
            <?= (!$pinConfigured || $lockedSeconds > 0) ? 'disabled' : 'autofocus' ?>
            required
        >

        <div class="pin-dots" id="pin-dots" role="presentation" aria-hidden="true">
            <span class="pin-dot" data-dot="0"></span>
            <span class="pin-dot" data-dot="1"></span>
            <span class="pin-dot" data-dot="2"></span>
            <span class="pin-dot" data-dot="3"></span>
            <span class="pin-dot" data-dot="4"></span>
            <span class="pin-dot" data-dot="5"></span>
        </div>

        <div class="pin-keypad" role="group" aria-label="PIN keypad">
            <?php foreach (['1', '2', '3', '4', '5', '6', '7', '8', '9'] as $digit): ?>
                <button
                    type="button"
                    class="keypad-btn"
                    data-digit="<?= $digit ?>"
                    <?= (!$pinConfigured || $lockedSeconds > 0) ? 'disabled' : '' ?>
                ><?= $digit ?></button>
            <?php endforeach; ?>

            <button
                type="button"
                class="keypad-btn keypad-btn-secondary"
                data-action="clear"
                <?= (!$pinConfigured || $lockedSeconds > 0) ? 'disabled' : '' ?>
            >Clear</button>

            <button
                type="button"
                class="keypad-btn"
                data-digit="0"
                <?= (!$pinConfigured || $lockedSeconds > 0) ? 'disabled' : '' ?>
            >0</button>

            <button
                type="button"
                class="keypad-btn keypad-btn-secondary"
                data-action="backspace"
                aria-label="Delete last digit"
                <?= (!$pinConfigured || $lockedSeconds > 0) ? 'disabled' : '' ?>
            >Del</button>
        </div>

        <button
            type="submit"
            id="pin-submit"
            class="btn btn-primary btn-full"
            <?= (!$pinConfigured || $lockedSeconds > 0) ? 'disabled' : '' ?>
        >Unlock Library</button>
    </form>

    <div class="lock-footer">
        <button type="button" id="theme-toggle" class="btn btn-ghost btn-sm">
            <span data-theme-label>Light Theme</span>
        </button>
    </div>
</section>
