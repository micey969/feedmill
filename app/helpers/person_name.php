<?php

function isValidPersonName(string $name): bool {
    return preg_match('/\A(?=.*\p{L})[\p{L}\p{M}\s\x{27}\x{2019}-]+\z/u', $name) === 1;
}

function formatPersonName(string $name): string {
    return preg_match('/\A[a-zA-Z\s]+\z/', $name) === 1
        ? ucwords(strtolower($name))
        : $name;
}
