<?php
declare(strict_types=1);

function adminExists(PDO $db): bool
{
    return (bool) $db->query('SELECT 1 FROM admins WHERE id=1')->fetchColumn();
}

function createInitialAdmin(PDO $db, mixed $username, mixed $email, mixed $password): void
{
    if (!is_string($username) || !preg_match('/^[a-zA-Z0-9._@-]{1,64}$/D', $username)) {
        throw new AppError('Nome utente non valido (1–64 caratteri alfanumerici o . _ @ -).');
    }
    if ($email !== null && (!is_string($email) || strlen($email) > 254
        || !filter_var($email, FILTER_VALIDATE_EMAIL))) {
        throw new AppError('Inserisci un indirizzo email valido.');
    }
    if (!is_string($password) || strlen($password) > 1024 || preg_match('/\A.{8,}\z/su', $password) !== 1) {
        throw new AppError('La password deve avere almeno 8 caratteri e non superare 1024 byte.');
    }
    atomic($db, function () use ($db, $username, $email, $password): void {
        if (adminExists($db)) {
            throw new AppError('L’amministratore è già configurato.', 409);
        }
        query($db, 'INSERT INTO admins (id, username, password_hash, email) VALUES (1, ?, ?, ?)',
            [$username, password_hash($password, PASSWORD_ARGON2ID), $email]);
        query($db, "DELETE FROM rate_limits WHERE scope='setup'");
    });
}
