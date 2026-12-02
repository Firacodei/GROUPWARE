<?php
/**
 * GROUPWARE - CSV Export & URL Validation Helpers
 */

/**
 * Stream a CSV file download and terminate execution.
 */
function outputCsvDownload(string $filename, array $headers, array $rows): void {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . preg_replace('/[^a-zA-Z0-9_\-.]/', '_', $filename) . '"');
    header('Pragma: no-cache');
    header('Expires: 0');

    $out = fopen('php://output', 'w');
    // UTF-8 BOM so Excel opens Unicode cleanly
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, $headers);
    foreach ($rows as $row) {
        fputcsv($out, $row);
    }
    fclose($out);
    exit;
}

/**
 * Validate an optional HTTP/HTTPS reference URL.
 * Returns sanitized URL string, null if empty, or false if invalid.
 */
function validateReferenceUrl(?string $rawUrl) {
    $trimmed = trim((string) $rawUrl);
    if ($trimmed === '') {
        return null;
    }
    if (strlen($trimmed) > 500 || !filter_var($trimmed, FILTER_VALIDATE_URL)) {
        return false;
    }
    $scheme = strtolower((string) parse_url($trimmed, PHP_URL_SCHEME));
    if (!in_array($scheme, ['http', 'https'], true)) {
        return false;
    }
    return $trimmed;
}
