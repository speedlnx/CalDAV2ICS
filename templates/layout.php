<?php

use App\Support\View;

/** @var string $title */
/** @var string $content */
/** @var string|null $userEmail */
/** @var string $csrfToken */
/** @var list<array{type: string, message: string}> $flashes */
?>
<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= View::e($title ?? 'CalDAV2ICS Bridge') ?> — CalDAV2ICS Bridge</title>
    <link rel="stylesheet" href="/assets/style.css">
</head>
<body>
<header class="topbar">
    <div class="container topbar-inner">
        <a class="brand" href="<?= $userEmail !== null ? '/dashboard' : '/login' ?>">CalDAV2ICS Bridge</a>
        <?php if ($userEmail !== null): ?>
            <nav class="nav-user">
                <span class="user-badge"><?= View::e($userEmail) ?></span>
                <form method="post" action="/logout" class="inline-form">
                    <input type="hidden" name="_csrf" value="<?= View::e($csrfToken) ?>">
                    <button type="submit" class="btn btn-secondary btn-sm">Esci</button>
                </form>
            </nav>
        <?php endif; ?>
    </div>
</header>

<main class="container main-content">
    <?php foreach ($flashes ?? [] as $flash): ?>
        <div class="alert alert-<?= View::e($flash['type']) ?>" role="alert">
            <?= View::e($flash['message']) ?>
        </div>
    <?php endforeach; ?>

    <?= $content ?>
</main>

<footer class="footer container">
    <p>CalDAV2ICS Bridge &middot; Feed ICS in sola lettura per Google Calendar</p>
</footer>

<script src="/assets/app.js" defer></script>
</body>
</html>
