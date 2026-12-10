<?php
declare(strict_types=1);

const MAX_UPLOAD_BYTES = 25 * 1024 * 1024;
const JOB_LIFETIME_SECONDS = 86400;

$conversions = [
    'docx-pdf' => [
        'label' => 'Word to PDF',
        'description' => 'Turn a Word document into a shareable PDF.',
        'input' => 'docx',
        'output' => 'pdf',
        'input_label' => 'Word document',
        'output_label' => 'PDF',
        'note' => 'The document layout is converted with LibreOffice.',
    ],
    'pdf-docx' => [
        'label' => 'PDF to Word',
        'description' => 'Extract selectable PDF text into an editable Word file.',
        'input' => 'pdf',
        'output' => 'docx',
        'input_label' => 'PDF document',
        'output_label' => 'Word document',
        'note' => 'Text is extracted; the original page layout and images are not preserved. Scanned PDFs need OCR.',
    ],
    'pptx-pdf' => [
        'label' => 'PowerPoint to PDF',
        'description' => 'Export a PowerPoint presentation as a PDF.',
        'input' => 'pptx',
        'output' => 'pdf',
        'input_label' => 'PowerPoint presentation',
        'output_label' => 'PDF',
        'note' => 'The presentation is converted with LibreOffice.',
    ],
    'docx-pptx' => [
        'label' => 'Word to PowerPoint',
        'description' => 'Turn document sections and paragraphs into presentation slides.',
        'input' => 'docx',
        'output' => 'pptx',
        'input_label' => 'Word document',
        'output_label' => 'PowerPoint presentation',
        'note' => 'Text is reorganized into slides; original document styling and images are not carried over.',
    ],
    'pdf-pptx' => [
        'label' => 'PDF to PowerPoint',
        'description' => 'Create editable slides from selectable PDF text.',
        'input' => 'pdf',
        'output' => 'pptx',
        'input_label' => 'PDF document',
        'output_label' => 'PowerPoint',
        'note' => 'Selectable text is placed on one slide per page. Page styling and scanned images are not preserved.',
    ],
    'pptx-docx' => [
        'label' => 'PowerPoint to Word',
        'description' => 'Collect slide titles, text, and tables in a Word document.',
        'input' => 'pptx',
        'output' => 'docx',
        'input_label' => 'PowerPoint presentation',
        'output_label' => 'Word',
        'note' => 'Editable text and tables are extracted; slide styling and images are not preserved.',
    ],
];

$mimeTypes = [
    'pdf' => 'application/pdf',
    'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
    'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
];

function h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function convertedFilename(string $originalFilename, string $extension): string
{
    $stem = pathinfo($originalFilename, PATHINFO_FILENAME);
    $safeStem = preg_replace('/[^A-Za-z0-9._-]+/', '-', $stem);
    $safeStem = trim(substr($safeStem ?? '', 0, 80), '.-_');

    return ($safeStem !== '' ? $safeStem : 'converted-document') . '.' . $extension;
}

function privateStoragePath(): string
{
    return rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR)
        . DIRECTORY_SEPARATOR
        . 'document-converter-'
        . substr(hash('sha256', __DIR__), 0, 12);
}

function removeJobDirectory(string $directory): void
{
    if (!is_dir($directory) || is_link($directory)) {
        return;
    }

    foreach (new DirectoryIterator($directory) as $entry) {
        if ($entry->isDot()) {
            continue;
        }

        $path = $entry->getPathname();
        if ($entry->isDir() && !$entry->isLink()) {
            removeJobDirectory($path);
        } else {
            unlink($path);
        }
    }

    rmdir($directory);
}

function cleanExpiredJobs(string $storagePath): void
{
    if (!is_dir($storagePath)) {
        return;
    }

    foreach (new DirectoryIterator($storagePath) as $entry) {
        if (!$entry->isDir() || $entry->isDot() || $entry->isLink()) {
            continue;
        }

        if (preg_match('/\A[a-f0-9]{32}\z/', $entry->getFilename()) !== 1) {
            continue;
        }

        if (time() - $entry->getMTime() > JOB_LIFETIME_SECONDS) {
            removeJobDirectory($entry->getPathname());
        }
    }
}

/**
 * Run a local conversion tool without invoking a shell or interpolating user input.
 *
 * @param list<string> $arguments
 * @return array{exit_code:int, output:string}
 */
function runProcess(
    array $arguments,
    int $timeoutSeconds = 180,
    string $startFailure = 'A required conversion program could not be started. Check the setup instructions.'
): array
{
    if (!function_exists('proc_open')) {
        throw new RuntimeException('PHP proc_open is required. Remove it from disable_functions and restart Apache.');
    }

    $pipes = [];
    $process = proc_open(
        $arguments,
        [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ],
        $pipes
    );

    if (!is_resource($process)) {
        throw new RuntimeException($startFailure);
    }

    fclose($pipes[0]);
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);

    $output = '';
    $startedAt = microtime(true);
    $exitCode = null;

    while (true) {
        foreach ([stream_get_contents($pipes[1]), stream_get_contents($pipes[2])] as $chunk) {
            if (is_string($chunk) && strlen($output) < 8192) {
                $output .= substr($chunk, 0, 8192 - strlen($output));
            }
        }
        $status = proc_get_status($process);

        if (!$status['running']) {
            $exitCode = $status['exitcode'];
            break;
        }

        if (microtime(true) - $startedAt > $timeoutSeconds) {
            proc_terminate($process);
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($process);
            throw new RuntimeException('Conversion took too long. Try a smaller document or try again later.');
        }

        usleep(100000);
    }

    foreach ([stream_get_contents($pipes[1]), stream_get_contents($pipes[2])] as $chunk) {
        if (is_string($chunk) && strlen($output) < 8192) {
            $output .= substr($chunk, 0, 8192 - strlen($output));
        }
    }
    fclose($pipes[1]);
    fclose($pipes[2]);
    $closeCode = proc_close($process);

    if ($exitCode === null || $exitCode < 0) {
        $exitCode = $closeCode;
    }

    return ['exit_code' => $exitCode, 'output' => trim($output)];
}

function failIfProcessFailed(array $result, string $fallback): void
{
    if ($result['exit_code'] === 0) {
        return;
    }

    $details = trim($result['output']);
    if ($details !== '') {
        $details = substr($details, 0, 700);
        throw new RuntimeException($fallback . ' Details: ' . $details);
    }

    throw new RuntimeException($fallback);
}

function officeProfileUri(string $profilePath): string
{
    $path = str_replace('\\', '/', $profilePath);
    $path = str_replace(' ', '%20', $path);

    return DIRECTORY_SEPARATOR === '\\' ? 'file:///' . $path : 'file://' . $path;
}

function documentHelperPath(): string
{
    $path = getenv('DOCUMENT_CONVERTER_HELPER')
        ?: __DIR__ . DIRECTORY_SEPARATOR . 'convert_documents.py';
    if (!is_file($path)) {
        throw new RuntimeException('The document conversion helper is missing. Restore convert_documents.py or set DOCUMENT_CONVERTER_HELPER.');
    }

    return $path;
}

function convertFile(
    string $conversion,
    string $sourcePath,
    string $targetPath,
    string $jobDirectory,
    string $pythonBinary,
    string $officeBinary,
    string $outputLabel
): void {
    $helperPath = documentHelperPath();
    $pythonConversions = [
        'pdf-docx' => 'pdf-to-docx',
        'docx-pptx' => 'docx-to-pptx',
        'pdf-pptx' => 'pdf-to-pptx',
        'pptx-docx' => 'pptx-to-docx',
    ];

    if (isset($pythonConversions[$conversion])) {
        $result = runProcess(
            [$pythonBinary, $helperPath, $pythonConversions[$conversion], $sourcePath, $targetPath],
            180,
            'Python could not be started. Install Python or set DOCUMENT_CONVERTER_PYTHON to its executable path.'
        );
        failIfProcessFailed(
            $result,
            'Could not create the ' . $outputLabel . ' file. Install the Python packages in requirements.txt.'
        );
        return;
    }

    $profilePath = $jobDirectory . DIRECTORY_SEPARATOR . 'office-profile';
    if (!mkdir($profilePath, 0700) && !is_dir($profilePath)) {
        throw new RuntimeException('Could not prepare the office conversion workspace.');
    }

    $filter = $conversion === 'docx-pdf' ? 'writer_pdf_Export' : 'impress_pdf_Export';
    $result = runProcess([
        $officeBinary,
        '--headless',
        '--nologo',
        '--nodefault',
        '--nolockcheck',
        '-env:UserInstallation=' . officeProfileUri($profilePath),
        '--convert-to',
        'pdf:' . $filter,
        '--outdir',
        $jobDirectory,
        $sourcePath,
    ], 180, 'LibreOffice could not be started. Install it or set DOCUMENT_CONVERTER_OFFICE to its executable path.');

    failIfProcessFailed(
        $result,
        'Could not create the PDF. Install LibreOffice and make sure its command-line program is available.'
    );

    if (!is_file($targetPath) || filesize($targetPath) === 0) {
        throw new RuntimeException('The office converter finished without creating a valid output file.');
    }
}

$isHttps = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || getenv('DOCUMENT_CONVERTER_COOKIE_SECURE') === '1';
if (function_exists('set_time_limit')) {
    set_time_limit(240);
}
session_set_cookie_params([
    'httponly' => true,
    'secure' => $isHttps,
    'samesite' => 'Lax',
]);
session_start();

$cspNonce = base64_encode(random_bytes(18));
header("Content-Security-Policy: default-src 'self'; style-src 'self' 'nonce-{$cspNonce}'; script-src 'self' 'nonce-{$cspNonce}'; img-src 'self' data:; object-src 'none'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'");
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: strict-origin-when-cross-origin');
header('Permissions-Policy: camera=(), microphone=(), geolocation=()');

if (!isset($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$storagePath = privateStoragePath();
if (!is_dir($storagePath) && !mkdir($storagePath, 0700, true) && !is_dir($storagePath)) {
    error_log('Document Converter could not create its private storage directory.');
    http_response_code(500);
    exit('The converter could not initialize private storage. Check the PHP temporary directory permissions.');
}
cleanExpiredJobs($storagePath);

if (isset($_GET['download'])) {
    $jobId = is_string($_GET['download']) ? $_GET['download'] : '';
    $document = $_SESSION['documents'][$jobId] ?? null;

    if (
        preg_match('/\A[a-f0-9]{32}\z/', $jobId) !== 1
        || !is_array($document)
        || !isset($document['path'], $document['directory'], $document['name'], $document['mime'])
        || !is_file($document['path'])
        || dirname($document['path']) !== $document['directory']
    ) {
        http_response_code(404);
        exit('This download is no longer available. Convert the file again to create a fresh download.');
    }

    header('Content-Type: ' . $document['mime']);
    header('Content-Length: ' . (string) filesize($document['path']));
    header('Content-Disposition: attachment; filename="' . $document['name'] . '"');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-store, max-age=0');
    readfile($document['path']);

    removeJobDirectory($document['directory']);
    unset($_SESSION['documents'][$jobId]);
    exit;
}

$errorMessage = '';
$successDocument = null;
$selectedConversion = 'docx-pdf';

if (isset($_SESSION['latest_document'])) {
    $latestId = $_SESSION['latest_document'];
    $successDocument = $_SESSION['documents'][$latestId] ?? null;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedConversion = $_POST['conversion'] ?? '';
    if (is_string($postedConversion) && isset($conversions[$postedConversion])) {
        $selectedConversion = $postedConversion;
    }

    $postedToken = $_POST['csrf_token'] ?? '';
    if (!is_string($postedToken) || !hash_equals($_SESSION['csrf_token'], $postedToken)) {
        http_response_code(400);
        $errorMessage = 'Your session expired. Refresh the page and try again.';
    } elseif (!is_string($postedConversion) || !isset($conversions[$postedConversion])) {
        http_response_code(400);
        $errorMessage = 'Choose one of the supported conversion types and try again.';
    } elseif (!isset($_FILES['document']) || !is_array($_FILES['document'])) {
        http_response_code(400);
        $errorMessage = 'Choose a document to convert.';
    } else {
        $conversionDetails = $conversions[$postedConversion];
        $upload = $_FILES['document'];
        $jobId = bin2hex(random_bytes(16));
        $jobDirectory = $storagePath . DIRECTORY_SEPARATOR . $jobId;

        try {
            if (
                !isset($upload['name'], $upload['tmp_name'], $upload['size'], $upload['error'])
                || !is_string($upload['name'])
                || !is_string($upload['tmp_name'])
                || !is_int($upload['size'])
                || !is_int($upload['error'])
            ) {
                $errorMessage = 'The upload metadata is invalid. Please choose the document and try again.';
            } elseif ($upload['error'] !== UPLOAD_ERR_OK) {
                $uploadError = $upload['error'] ?? UPLOAD_ERR_NO_FILE;
                $errorMessage = match ($uploadError) {
                    UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'That file is larger than the server upload limit. Choose a smaller file or increase the PHP upload limit.',
                    UPLOAD_ERR_PARTIAL => 'The upload was interrupted. Please choose the file and try again.',
                    UPLOAD_ERR_NO_FILE => 'Choose a document to convert.',
                    default => 'The upload failed. Check the available disk space and try again.',
                };
            } elseif (!is_uploaded_file($upload['tmp_name'])) {
                $errorMessage = 'The uploaded file could not be verified. Please try again.';
            } elseif ($upload['size'] < 1 || $upload['size'] > MAX_UPLOAD_BYTES) {
                $errorMessage = 'Choose a file smaller than 25 MB.';
            } elseif (strtolower(pathinfo($upload['name'], PATHINFO_EXTENSION)) !== $conversionDetails['input']) {
                $errorMessage = 'Choose a .' . strtoupper($conversionDetails['input']) . ' file for this conversion.';
            } else {
                $finfo = new finfo(FILEINFO_MIME_TYPE);
                $actualMime = $finfo->file($upload['tmp_name']);
                $expectedMime = $mimeTypes[$conversionDetails['input']];
                $isExpectedMime = $actualMime === $expectedMime
                    || ($conversionDetails['input'] !== 'pdf' && in_array($actualMime, ['application/zip', 'application/octet-stream'], true));

                if (!$isExpectedMime) {
                    $errorMessage = 'The file contents do not match the selected document type.';
                } elseif (!mkdir($jobDirectory, 0700)) {
                    throw new RuntimeException('Could not prepare a private workspace for this conversion.');
                } else {
                    $sourcePath = $jobDirectory . DIRECTORY_SEPARATOR . 'converted.' . $conversionDetails['input'];
                    $targetPath = $jobDirectory . DIRECTORY_SEPARATOR . 'converted.' . $conversionDetails['output'];

                    if (!move_uploaded_file($upload['tmp_name'], $sourcePath)) {
                        throw new RuntimeException('The uploaded file could not be saved to private storage.');
                    }

                    $pythonBinary = getenv('DOCUMENT_CONVERTER_PYTHON') ?: (PHP_OS_FAMILY === 'Windows' ? 'python' : 'python3');
                    $officeBinary = getenv('DOCUMENT_CONVERTER_OFFICE') ?: (PHP_OS_FAMILY === 'Windows' ? 'soffice.exe' : 'soffice');

                    $helperPath = documentHelperPath();
                    $validation = runProcess([
                        $pythonBinary,
                        $helperPath,
                        'validate',
                        $sourcePath,
                        $conversionDetails['input'],
                    ], 30, 'Python could not be started. Install Python or set DOCUMENT_CONVERTER_PYTHON to its executable path.');
                    failIfProcessFailed($validation, 'This file is damaged or is not a valid .' . strtoupper($conversionDetails['input']) . ' document.');

                    convertFile(
                        $postedConversion,
                        $sourcePath,
                        $targetPath,
                        $jobDirectory,
                        $pythonBinary,
                        $officeBinary,
                        $conversionDetails['output_label']
                    );

                    if (!is_file($targetPath) || filesize($targetPath) === 0) {
                        throw new RuntimeException('Conversion did not create an output file. Check the server setup and try again.');
                    }

                    $outputValidation = runProcess([
                        $pythonBinary,
                        $helperPath,
                        'validate',
                        $targetPath,
                        $conversionDetails['output'],
                    ], 30, 'Python could not be started to validate the converted file.');
                    failIfProcessFailed(
                        $outputValidation,
                        'The converter did not create a valid .' . strtoupper($conversionDetails['output']) . ' file.'
                    );

                    $downloadName = convertedFilename($upload['name'], $conversionDetails['output']);
                    $_SESSION['documents'][$jobId] = [
                        'path' => $targetPath,
                        'directory' => $jobDirectory,
                        'name' => $downloadName,
                        'mime' => $mimeTypes[$conversionDetails['output']],
                    ];
                    $_SESSION['latest_document'] = $jobId;
                    session_write_close();
                    header('Location: ' . basename(__FILE__));
                    exit;
                }
            }
        } catch (Throwable $exception) {
            error_log('Document Converter: ' . $exception->getMessage());
            if (is_dir($jobDirectory)) {
                removeJobDirectory($jobDirectory);
            }
            $errorMessage = $exception->getMessage();
        }
    }
}

$downloadUrl = '';
if (is_array($successDocument) && isset($_SESSION['latest_document'])) {
    $downloadUrl = '?download=' . rawurlencode($_SESSION['latest_document']);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" id="browser-theme-color" content="#f5f7f8">
    <meta name="description" content="Convert Word documents, PDFs, and PowerPoint presentations in a few simple steps.">
    <title>Paperplane — Document converter</title>
    <script nonce="<?= h($cspNonce) ?>">
        (() => {
            let savedTheme = null;
            try {
                savedTheme = localStorage.getItem('paperplane-theme');
            } catch {
                // Use the system preference when browser storage is unavailable.
            }
            const prefersDark = window.matchMedia('(prefers-color-scheme: dark)').matches;
            document.documentElement.dataset.theme =
                savedTheme === 'dark' || savedTheme === 'light'
                    ? savedTheme
                    : (prefersDark ? 'dark' : 'light');
        })();
    </script>
    <style nonce="<?= h($cspNonce) ?>">
        :root {
            color-scheme: light;
            --ink: #172a3a;
            --muted: #657583;
            --line: #e4e9ec;
            --surface: #ffffff;
            --canvas: #f5f7f8;
            --blue: #176f86;
            --blue-dark: #10586c;
            --blue-soft: #e8f4f6;
            --green: #237b58;
            --green-soft: #eaf5ef;
            --red: #a53d36;
            --red-soft: #fff0ee;
            --shadow: 0 24px 70px rgba(25, 45, 59, .08);
        }

        * { box-sizing: border-box; }

        body {
            margin: 0;
            background: var(--canvas);
            color: var(--ink);
            font-family: Inter, ui-sans-serif, system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif;
            font-size: 15px;
            line-height: 1.55;
        }

        a { color: inherit; }
        button, input { font: inherit; }
        .shell { width: min(1120px, calc(100% - 48px)); margin: 0 auto; }

        .topbar {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 16px;
            min-height: 82px;
            border-bottom: 1px solid var(--line);
        }

        .topbar-actions { display: flex; align-items: center; gap: 16px; }
        .theme-toggle {
            display: inline-flex;
            min-height: 38px;
            align-items: center;
            justify-content: center;
            gap: 8px;
            padding: 0 12px;
            border: 1px solid var(--line);
            border-radius: 999px;
            background: var(--surface);
            color: var(--ink);
            font-size: 12px;
            font-weight: 650;
            cursor: pointer;
            transition: border-color .16s ease, background .16s ease, color .16s ease;
        }
        .theme-toggle:hover { border-color: #b6d2d8; }
        .theme-toggle:focus-visible { outline: 3px solid rgba(23, 111, 134, .3); outline-offset: 3px; }
        .theme-toggle svg { width: 16px; height: 16px; flex: 0 0 16px; }
        .theme-icon-moon { display: none; }

        :root[data-theme="dark"] {
            color-scheme: dark;
            --ink: #e7eef2;
            --muted: #a9bac5;
            --line: #344550;
            --surface: #1d2b35;
            --canvas: #111b22;
            --blue: #5fc1d3;
            --blue-dark: #4aa9bc;
            --blue-soft: #203c46;
            --green: #64c291;
            --green-soft: #1c382d;
            --red: #ff9a91;
            --red-soft: #412925;
            --shadow: 0 24px 70px rgba(0, 0, 0, .24);
        }
        :root[data-theme="dark"] .panel,
        :root[data-theme="dark"] .side-panel { border-color: var(--line); }
        :root[data-theme="dark"] .conversion-option input:checked + label { background: #203640; }
        :root[data-theme="dark"] .drop-zone { border-color: #465964; background: #17242c; }
        :root[data-theme="dark"] .drop-zone:focus-within,
        :root[data-theme="dark"] .drop-zone.is-dragging { background: #1c333d; }
        :root[data-theme="dark"] .conversion-note,
        :root[data-theme="dark"] .requirements { background: #17242c; color: var(--muted); }
        :root[data-theme="dark"] .requirements strong { color: var(--ink); }
        :root[data-theme="dark"] .result-card { border-color: #365845; }
        :root[data-theme="dark"] .result-heading { color: #85ddb0; }
        :root[data-theme="dark"] .result-copy { color: #b4d7c3; }
        :root[data-theme="dark"] .alert { border-color: #67413c; color: #ffc0ba; }
        :root[data-theme="dark"] .step-label,
        :root[data-theme="dark"] footer { color: #9cabb4; }
        :root[data-theme="dark"] .theme-icon-sun { display: none; }
        :root[data-theme="dark"] .theme-icon-moon { display: block; }

        .brand { display: inline-flex; align-items: center; gap: 11px; text-decoration: none; }
        .brand-mark {
            display: grid;
            width: 38px;
            height: 38px;
            place-items: center;
            border-radius: 12px;
            background: var(--blue);
            color: white;
        }
        .brand-mark svg { width: 22px; height: 22px; }
        .brand-name { font-size: 18px; font-weight: 750; letter-spacing: -.04em; }
        .brand-name span { color: var(--blue); }
        .top-note { color: var(--muted); font-size: 13px; }

        .hero { padding: 66px 0 34px; text-align: center; }
        .eyebrow {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            margin: 0 0 16px;
            color: var(--blue);
            font-size: 12px;
            font-weight: 750;
            letter-spacing: .12em;
            text-transform: uppercase;
        }
        .eyebrow::before { width: 7px; height: 7px; border-radius: 50%; background: #45a77e; content: ""; }
        h1 { margin: 0; font-size: clamp(36px, 5vw, 54px); line-height: 1.08; letter-spacing: -.055em; }
        .hero-copy { max-width: 600px; margin: 17px auto 0; color: var(--muted); font-size: 16px; }

        .workspace {
            display: grid;
            grid-template-columns: minmax(0, 1fr) 330px;
            gap: 22px;
            align-items: start;
            padding-bottom: 50px;
        }

        .panel, .side-panel { border: 1px solid var(--line); border-radius: 18px; background: var(--surface); box-shadow: var(--shadow); }
        .panel { padding: 30px; }
        .side-panel { padding: 24px; box-shadow: 0 14px 40px rgba(25, 45, 59, .045); }
        .panel-heading { display: flex; justify-content: space-between; gap: 16px; align-items: flex-start; margin-bottom: 23px; }
        h2, h3, p { margin-top: 0; }
        h2 { margin-bottom: 5px; font-size: 20px; letter-spacing: -.025em; }
        .section-subtitle { margin-bottom: 0; color: var(--muted); font-size: 13px; }
        .step-label { color: #82909a; font-size: 11px; font-weight: 700; letter-spacing: .08em; text-transform: uppercase; }

        .conversion-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 10px; }
        .conversion-option { position: relative; }
        .conversion-option input { position: absolute; width: 1px; height: 1px; opacity: 0; }
        .conversion-option label {
            display: block;
            min-height: 104px;
            padding: 15px;
            border: 1px solid var(--line);
            border-radius: 12px;
            cursor: pointer;
            transition: border-color .16s ease, background .16s ease, transform .16s ease;
        }
        .conversion-option label:hover { transform: translateY(-1px); border-color: #b6d2d8; }
        .conversion-option input:checked + label { border-color: var(--blue); background: #f2f9fa; box-shadow: inset 0 0 0 1px var(--blue); }
        .conversion-option input:focus-visible + label { outline: 3px solid rgba(23, 111, 134, .25); outline-offset: 3px; }
        .option-title { display: flex; justify-content: space-between; align-items: center; gap: 8px; margin-bottom: 7px; font-size: 14px; font-weight: 730; }
        .option-arrow { color: var(--blue); font-size: 16px; }
        .option-description { margin: 0; color: var(--muted); font-size: 12px; line-height: 1.45; }

        .upload-label { display: block; margin: 24px 0 9px; font-size: 13px; font-weight: 700; }
        .drop-zone {
            display: grid;
            min-height: 168px;
            place-items: center;
            padding: 23px;
            border: 1.5px dashed #cbd6db;
            border-radius: 13px;
            background: #fbfcfc;
            text-align: center;
            transition: border-color .16s ease, background .16s ease;
        }
        .drop-zone:focus-within, .drop-zone.is-dragging { border-color: var(--blue); background: #f3fafb; }
        .upload-icon { display: grid; width: 42px; height: 42px; margin: 0 auto 10px; place-items: center; border-radius: 13px; background: var(--blue-soft); color: var(--blue); }
        .upload-icon svg { width: 21px; height: 21px; }
        .drop-title { margin-bottom: 2px; font-size: 14px; font-weight: 700; }
        .drop-help { margin: 0; color: var(--muted); font-size: 12px; }
        .browse-label { color: var(--blue); text-decoration: underline; text-underline-offset: 3px; cursor: pointer; }
        .file-input { position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0, 0, 0, 0); white-space: nowrap; clip-path: inset(50%); }
        .file-input:focus-visible + .drop-zone { outline: 3px solid rgba(23, 111, 134, .25); outline-offset: 3px; }
        .file-name { max-width: 100%; margin-top: 8px; overflow: hidden; color: var(--blue-dark); font-size: 12px; font-weight: 650; text-overflow: ellipsis; white-space: nowrap; }

        .conversion-note { display: flex; gap: 9px; margin: 14px 0 0; padding: 11px 12px; border-radius: 9px; background: #f5f7f8; color: #596a75; font-size: 12px; }
        .conversion-note svg { flex: 0 0 16px; width: 16px; height: 16px; margin-top: 1px; color: var(--blue); }
        .submit-button, .download-button {
            display: inline-flex;
            width: 100%;
            min-height: 49px;
            align-items: center;
            justify-content: center;
            gap: 9px;
            margin-top: 20px;
            border: 0;
            border-radius: 10px;
            background: var(--blue);
            color: white;
            font-size: 14px;
            font-weight: 720;
            text-decoration: none;
            cursor: pointer;
            transition: background .16s ease, transform .16s ease;
        }
        .submit-button:hover, .download-button:hover { transform: translateY(-1px); background: var(--blue-dark); }
        .submit-button:focus-visible, .download-button:focus-visible { outline: 3px solid rgba(23, 111, 134, .3); outline-offset: 3px; }
        .submit-button:disabled { cursor: wait; opacity: .7; transform: none; }
        .submit-button svg, .download-button svg { width: 17px; height: 17px; }
        .privacy-copy { margin: 11px 0 0; color: #84919a; font-size: 11px; text-align: center; }

        .alert { margin: 0 0 19px; padding: 13px 15px; border: 1px solid #f2d1ce; border-radius: 10px; background: var(--red-soft); color: #84322c; font-size: 13px; }
        .result-card { margin-bottom: 21px; padding: 18px; border: 1px solid #cfe7d9; border-radius: 12px; background: var(--green-soft); }
        .result-heading { display: flex; gap: 10px; align-items: center; margin-bottom: 3px; color: #1c6848; font-size: 14px; font-weight: 750; }
        .result-heading svg { width: 19px; height: 19px; }
        .result-copy { margin: 0; color: #4a6d5b; font-size: 12px; }
        .result-card .download-button { margin-top: 14px; background: var(--green); }
        .result-card .download-button:hover { background: #1b6548; }

        .side-panel h3 { margin-bottom: 17px; font-size: 15px; letter-spacing: -.01em; }
        .feature { display: flex; gap: 12px; margin: 16px 0; }
        .feature-icon { display: grid; width: 34px; height: 34px; flex: 0 0 34px; place-items: center; border-radius: 10px; background: var(--blue-soft); color: var(--blue); }
        .feature-icon svg { width: 17px; height: 17px; }
        .feature strong { display: block; margin-bottom: 2px; font-size: 12px; }
        .feature p { margin: 0; color: var(--muted); font-size: 11px; line-height: 1.5; }
        .side-divider { height: 1px; margin: 20px 0; background: var(--line); }
        .privacy-title { margin-bottom: 5px; font-size: 12px; font-weight: 740; }
        .privacy-text { margin: 0; color: var(--muted); font-size: 11px; line-height: 1.55; }
        .requirements { margin-top: 13px; padding: 12px; border-radius: 9px; background: #f5f7f8; color: var(--muted); font-size: 11px; line-height: 1.55; }
        .requirements strong { display: block; margin-bottom: 3px; color: var(--ink); }

        footer { padding: 20px 0 30px; border-top: 1px solid var(--line); color: #87939b; font-size: 11px; text-align: center; }

        @media (max-width: 800px) {
            .workspace { grid-template-columns: minmax(0, 1fr); }
            .side-panel { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 12px 24px; }
            .side-panel > h3, .side-divider, .requirements { grid-column: 1 / -1; }
            .side-panel > h3 { margin-bottom: 2px; }
            .feature { margin: 0; }
            .privacy-title { align-self: end; }
        }
        @media (max-width: 560px) {
            .shell { width: min(100% - 28px, 520px); }
            .topbar { min-height: 68px; }
            .top-note { max-width: 130px; font-size: 11px; text-align: right; }
            .hero { padding: 45px 0 27px; }
            .hero-copy { font-size: 14px; }
            .panel { padding: 20px 16px; }
            .conversion-grid { gap: 8px; }
            .conversion-option label { min-height: 112px; padding: 12px 10px; }
            .option-title { font-size: 12px; }
            .option-description { font-size: 11px; }
            .side-panel { display: block; padding: 19px; }
            .side-panel > h3 { margin-bottom: 15px; }
            .feature { margin: 14px 0; }
            .side-divider { margin: 17px 0; }
        }
        @media (prefers-reduced-motion: reduce) {
            *, *::before, *::after { scroll-behavior: auto !important; transition-duration: .01ms !important; }
        }
    </style>
</head>
<body>
    <header class="shell topbar">
        <a class="brand" href="<?= h(basename(__FILE__)) ?>" aria-label="Paperplane home">
            <span class="brand-mark" aria-hidden="true">
                <svg viewBox="0 0 24 24" fill="none"><path d="m3.7 11 16.1-7-5.3 16-3.1-6.2L3.7 11Z" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"/><path d="m11.4 13.8 4.1-4.1" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg>
            </span>
            <span class="brand-name">paper<span>plane</span></span>
        </a>
        <div class="topbar-actions">
            <span class="top-note">A simpler way to work with documents</span>
            <button
                class="theme-toggle"
                id="theme-toggle"
                type="button"
                aria-label="Switch to dark theme"
                aria-pressed="false"
                title="Switch to dark theme"
            >
                <svg class="theme-icon-sun" viewBox="0 0 24 24" fill="none" aria-hidden="true">
                    <circle cx="12" cy="12" r="4" stroke="currentColor" stroke-width="1.7"/>
                    <path d="M12 2v2m0 16v2M4.93 4.93l1.42 1.42m11.3 11.3 1.42 1.42M2 12h2m16 0h2M4.93 19.07l1.42-1.42m11.3-11.3 1.42-1.42" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"/>
                </svg>
                <svg class="theme-icon-moon" viewBox="0 0 24 24" fill="none" aria-hidden="true">
                    <path d="M20.2 15.4A8.5 8.5 0 0 1 8.6 3.8 8.5 8.5 0 1 0 20.2 15.4Z" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"/>
                </svg>
                <span id="theme-toggle-label">Dark mode</span>
            </button>
        </div>
    </header>

    <main class="shell">
        <section class="hero">
            <p class="eyebrow">Your documents, in the right format</p>
            <h1>Make file conversion<br>feel effortless.</h1>
            <p class="hero-copy">Convert Word documents, PDFs, and presentations in a few simple steps. No confusing tools, just the format you need.</p>
        </section>

        <div class="workspace">
            <section class="panel" aria-labelledby="convert-heading">
                <div class="panel-heading">
                    <div>
                        <h2 id="convert-heading">Choose a conversion</h2>
                        <p class="section-subtitle">Select a tool, then add your document.</p>
                    </div>
                    <span class="step-label">Step 1 of 2</span>
                </div>

                <?php if ($errorMessage !== ''): ?>
                    <div class="alert" role="alert"><?= h($errorMessage) ?></div>
                <?php endif; ?>

                <?php if ($downloadUrl !== '' && is_array($successDocument)): ?>
                    <div class="result-card" role="status">
                        <div class="result-heading">
                            <svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="m5 12.5 4.3 4.3L19 7" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>
                            Your file is ready
                        </div>
                        <p class="result-copy">Download your converted document. It is removed after download; otherwise, it becomes eligible for cleanup after 24 hours.</p>
                        <a class="download-button" href="<?= h($downloadUrl) ?>">
                            <svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M12 3v12m0 0 4-4m-4 4-4-4M5 17v3h14v-3" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>
                            Download converted file
                        </a>
                    </div>
                <?php endif; ?>

                <form id="conversion-form" method="post" enctype="multipart/form-data">
                    <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token']) ?>">

                    <div class="conversion-grid" role="radiogroup" aria-label="Conversion type">
                        <?php foreach ($conversions as $key => $conversion): ?>
                            <div class="conversion-option">
                                <input
                                    type="radio"
                                    name="conversion"
                                    id="conversion-<?= h($key) ?>"
                                    value="<?= h($key) ?>"
                                    data-extension="<?= h($conversion['input']) ?>"
                                    data-input-label="<?= h($conversion['input_label']) ?>"
                                    data-output-label="<?= h($conversion['output_label']) ?>"
                                    data-output-format="<?= h($conversion['output']) ?>"
                                    data-note="<?= h($conversion['note']) ?>"
                                    <?= $selectedConversion === $key ? 'checked' : '' ?>
                                >
                                <label for="conversion-<?= h($key) ?>">
                                    <span class="option-title"><?= h($conversion['label']) ?><span class="option-arrow" aria-hidden="true">→</span></span>
                                    <span class="option-description"><?= h($conversion['description']) ?></span>
                                </label>
                            </div>
                        <?php endforeach; ?>
                    </div>

                    <label class="upload-label" for="document">Step 2: Add your document</label>
                    <input class="file-input" type="file" id="document" name="document" accept=".<?= h($conversions[$selectedConversion]['input']) ?>" aria-label="<?= h($conversions[$selectedConversion]['input_label']) ?>" required>
                    <div class="drop-zone" id="drop-zone">
                        <div>
                            <span class="upload-icon" aria-hidden="true">
                                <svg viewBox="0 0 24 24" fill="none"><path d="M12 16V4m0 0L8 8m4-4 4 4M5 15v4h14v-4" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>
                            </span>
                            <p class="drop-title">Drop your file here or <label class="browse-label" for="document">browse</label></p>
                            <p class="drop-help">One document at a time · Maximum file size 25 MB</p>
                            <p class="file-name" id="file-name" aria-live="polite"></p>
                        </div>
                    </div>

                    <p class="conversion-note" id="conversion-note">
                        <svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="12" cy="12" r="9" stroke="currentColor" stroke-width="1.7"/><path d="M12 11v5m0-8h.01" stroke="currentColor" stroke-width="1.9" stroke-linecap="round"/></svg>
                        <span><?= h($conversions[$selectedConversion]['note']) ?></span>
                    </p>

                    <button class="submit-button" id="submit-button" type="submit">
                        <svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M4 12h15m0 0-5-5m5 5-5 5" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>
                        <?php $outputLabels = ['pdf' => 'PDF', 'docx' => 'Word', 'pptx' => 'PowerPoint']; ?>
                        <span id="submit-label">Convert to <?= h($outputLabels[$conversions[$selectedConversion]['output']] ?? 'PDF') ?></span>
                    </button>
                    <p class="privacy-copy">Your file is stored privately, removed after download, and eligible for cleanup after 24 hours.</p>
                </form>
            </section>

            <aside class="side-panel" aria-label="How this converter works">
                <h3>Simple, secure, straightforward.</h3>
                <div class="feature">
                    <span class="feature-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none"><path d="M12 3 5 6v5c0 4.4 2.8 7.8 7 10 4.2-2.2 7-5.6 7-10V6l-7-3Z" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"/><path d="m9 12 2 2 4-4" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"/></svg></span>
                    <div><strong>Private by design</strong><p>Uploads stay in private server storage and are not exposed as public links.</p></div>
                </div>
                <div class="feature">
                    <span class="feature-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none"><path d="M12 3v3m0 12v3M3 12h3m12 0h3M5.6 5.6l2.1 2.1m8.6 8.6 2.1 2.1m0-12.8-2.1 2.1m-8.6 8.6-2.1 2.1" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/><circle cx="12" cy="12" r="4" stroke="currentColor" stroke-width="1.8"/></svg></span>
                    <div><strong>The right tool for the job</strong><p>Each format has its own conversion path and clear expectations.</p></div>
                </div>
                <div class="feature">
                    <span class="feature-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none"><path d="M5 5h14v14H5zM8 9h8M8 12h8m-8 3h5" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"/></svg></span>
                    <div><strong>No surprises</strong><p>Formatting limitations are explained before you start a conversion.</p></div>
                </div>
                <div class="side-divider"></div>
                <p class="privacy-title">A note about your files</p>
                <p class="privacy-text">Files are processed on this server. Download your result before leaving; files are removed after download, and expired temporary files are purged on a later request.</p>
                <div class="requirements">
                    <strong>Server setup required</strong>
                    PHP, Python with the packages in <code>requirements.txt</code>, and LibreOffice for Word and PowerPoint PDF exports.
                </div>
            </aside>
        </div>
    </main>

    <footer><div class="shell">Paperplane Document Converter · Files are processed locally by this website's server.</div></footer>

    <script nonce="<?= h($cspNonce) ?>">
        (() => {
            const themeToggle = document.getElementById('theme-toggle');
            const themeToggleLabel = document.getElementById('theme-toggle-label');
            const browserThemeColor = document.getElementById('browser-theme-color');
            function applyTheme(theme) {
                const isDark = theme === 'dark';
                document.documentElement.dataset.theme = isDark ? 'dark' : 'light';
                themeToggle.setAttribute('aria-pressed', String(isDark));
                themeToggle.setAttribute('aria-label', `Switch to ${isDark ? 'light' : 'dark'} theme`);
                themeToggle.title = `Switch to ${isDark ? 'light' : 'dark'} theme`;
                themeToggleLabel.textContent = isDark ? 'Light mode' : 'Dark mode';
                browserThemeColor.content = isDark ? '#111b22' : '#f5f7f8';
            }

            applyTheme(document.documentElement.dataset.theme === 'dark' ? 'dark' : 'light');

            themeToggle.addEventListener('click', () => {
                const nextTheme = document.documentElement.dataset.theme === 'dark' ? 'light' : 'dark';
                applyTheme(nextTheme);
                try {
                    localStorage.setItem('paperplane-theme', nextTheme);
                } catch {
                    // The button still works for this page when browser storage is unavailable.
                }
            });

            const form = document.getElementById('conversion-form');
            const fileInput = document.getElementById('document');
            const fileName = document.getElementById('file-name');
            const dropZone = document.getElementById('drop-zone');
            const note = document.querySelector('#conversion-note span');
            const submitLabel = document.getElementById('submit-label');
            const submitButton = document.getElementById('submit-button');
            const options = [...document.querySelectorAll('input[name="conversion"]')];

            function updateConversion() {
                const selected = options.find((option) => option.checked);
                if (!selected) return;

                fileInput.accept = `.${selected.dataset.extension}`;
                fileInput.setAttribute('aria-label', selected.dataset.inputLabel);
                note.textContent = selected.dataset.note;
                const outputNames = { pdf: 'PDF', docx: 'Word', pptx: 'PowerPoint' };
                submitLabel.textContent = `Convert to ${outputNames[selected.dataset.outputFormat]}`;
                fileInput.value = '';
                fileName.textContent = '';
            }

            options.forEach((option) => option.addEventListener('change', updateConversion));
            fileInput.addEventListener('change', () => {
                fileName.textContent = fileInput.files.length ? fileInput.files[0].name : '';
            });

            ['dragenter', 'dragover'].forEach((eventName) => {
                dropZone.addEventListener(eventName, (event) => {
                    event.preventDefault();
                    dropZone.classList.add('is-dragging');
                });
            });
            ['dragleave', 'drop'].forEach((eventName) => {
                dropZone.addEventListener(eventName, (event) => {
                    event.preventDefault();
                    dropZone.classList.remove('is-dragging');
                });
            });
            dropZone.addEventListener('drop', (event) => {
                const files = event.dataTransfer.files;
                if (files.length) {
                    fileInput.files = files;
                    fileInput.dispatchEvent(new Event('change', { bubbles: true }));
                }
            });

            form.addEventListener('submit', (event) => {
                if (!fileInput.files.length) {
                    event.preventDefault();
                    fileInput.focus();
                    return;
                }
                submitButton.disabled = true;
                submitLabel.textContent = 'Converting your file…';
            });
        })();
    </script>
</body>
</html>
