# Paperplane document converter

Paperplane converts files between Word (`.docx`), PDF (`.pdf`), and PowerPoint (`.pptx`) in every supported direction:

| From | To |
| --- | --- |
| Word | PDF, PowerPoint |
| PDF | Word, PowerPoint |
| PowerPoint | PDF, Word |

The site validates uploads, limits them to 25 MB, uses random server-side filenames, stores temporary files outside the public web root, and removes a file after its one-time download. Abandoned files become eligible for cleanup after 24 hours and are purged on a later request.

## Conversion behavior

- **Word to PDF** and **PowerPoint to PDF** use headless LibreOffice.
- **Word to PowerPoint** generates presentation slides from document headings, paragraphs, and tables.
- **PDF to Word** extracts selectable text into editable Word paragraphs, inserting page breaks. It cannot reconstruct the PDF's exact layout, fonts, or images.
- **PDF to PowerPoint** creates one editable text slide per PDF page. It does not preserve page styling or embedded images.
- **PowerPoint to Word** extracts slide titles, editable text, and tables into Word. It does not preserve slide layout or images.
- Password-protected and scanned PDFs are not supported. OCR is not included.

This supports every direction among the three listed formats, not every file type in existence. Office-file-to-PDF rendering still depends on the source file, fonts, and LibreOffice; check important documents before relying on the output.

## Deploy with Docker

Docker packages PHP/Apache, LibreOffice, the Python conversion libraries, and their runtime together. Docker Desktop on Windows or Docker Engine with the Compose plugin on Linux is required.

From this directory, build and start the application:

```sh
cp .env.example .env
# Set DOCUMENT_CONVERTER_COOKIE_SECURE=1 in .env after configuring HTTPS.
docker compose up --build -d
```

Open [http://localhost:8080](http://localhost:8080). The port is bound to localhost for local use and a same-host reverse proxy. Check status and logs with:

```sh
docker compose ps
docker compose logs -f document-converter
```

Stop it with:

```sh
docker compose down
```

The container has a 2 GB memory limit and a 25 MB upload limit. For a public deployment, keep it behind a TLS-enabled reverse proxy, configure that proxy to reach `127.0.0.1:8080`, and set `DOCUMENT_CONVERTER_COOKIE_SECURE=1` for the application. Do not expose the plain HTTP application port directly to the internet.

## Run under XAMPP on Windows

1. Install Python and run `python -m pip install -r requirements.txt` from this directory.
2. Install LibreOffice and ensure `soffice.exe` is on Apache's `PATH`.
3. Enable PHP's `fileinfo` extension and `proc_open`; in `php.ini`, set `upload_max_filesize = 25M` and `post_max_size = 27M`, then restart Apache.
4. Open `http://localhost/Web_Prog_php_files/Week_10(Nov%202,%202026)/week_10.php`.

The included `.htaccess` blocks access to converter support files and disables directory listings; ensure Apache permits `.htaccess` overrides for this folder.

The workspace path contains spaces and punctuation; URL-encode it when entering the address.

### Executable path overrides

Configure these environment variables for Apache when the executables are not on its `PATH`, then restart Apache:

- `DOCUMENT_CONVERTER_PYTHON`: Python executable (defaults to `python` on Windows and `python3` elsewhere).
- `DOCUMENT_CONVERTER_OFFICE`: LibreOffice executable (defaults to `soffice.exe` on Windows and `soffice` elsewhere).
- `DOCUMENT_CONVERTER_HELPER`: optional full path to `convert_documents.py` (normally detected beside `week_10.php`).
- `DOCUMENT_CONVERTER_COOKIE_SECURE=1`: set secure session cookies when HTTPS terminates at a trusted reverse proxy.

Python package dependencies are declared in `requirements.txt`. PDF text extraction uses `pypdf`; PDF-to-Word and PDF-to-PowerPoint do not require Poppler or an external PDF service.

## Tests

Run the conversion regression tests from this directory after installing `requirements.txt`:

```sh
python -m unittest discover -s tests -v
```

## Production checklist

The included Docker setup is a deployable, single-container application, not a fully managed public conversion service. Before handling public traffic:

- Configure HTTPS at a reverse proxy and set `Secure` session cookies.
- Add authentication or rate limiting and a background queue if conversions may be frequent or concurrent.
- Keep PHP, Python packages, LibreOffice, the base image, and host operating system updated.
- Add malware scanning and isolate converters further if processing files from untrusted users.
- Monitor resource use, storage, and conversion errors; retain only files your privacy policy allows.
- Review the applicable licenses and fonts for your deployment.
