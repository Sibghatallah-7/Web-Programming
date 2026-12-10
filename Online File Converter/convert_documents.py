#!/usr/bin/env python3
"""Local helpers for validating and converting supported document formats."""

import sys
import textwrap
import zipfile
from pathlib import Path
from xml.etree import ElementTree


MAX_ARCHIVE_BYTES = 150 * 1024 * 1024
MAX_XML_BYTES = 50 * 1024 * 1024
MAX_SLIDES = 250
MAX_PDF_PAGES = 250
MAX_EXTRACTED_TEXT_BYTES = 25 * 1024 * 1024


class ConversionError(Exception):
    """An expected, user-actionable conversion error."""


def validate_document(path: Path, extension: str) -> None:
    if not path.is_file() or path.stat().st_size == 0:
        raise ConversionError("The uploaded file is empty or unavailable.")

    if extension == "pdf":
        pdf_module = require_package("pypdf", "pypdf")
        try:
            reader = pdf_module.PdfReader(str(path), strict=False)
            if reader.is_encrypted:
                raise ConversionError("Password-protected PDF files are not supported.")
            if not reader.pages:
                raise ConversionError("The PDF does not contain any pages.")
            if len(reader.pages) > MAX_PDF_PAGES:
                raise ConversionError(f"PDF files are limited to {MAX_PDF_PAGES} pages.")
        except ConversionError:
            raise
        except Exception as error:
            raise ConversionError("The file is damaged or is not a valid PDF document.") from error
        return

    required_files = {
        "docx": ("[Content_Types].xml", "word/document.xml"),
        "pptx": ("[Content_Types].xml", "ppt/presentation.xml"),
    }
    if extension not in required_files:
        raise ConversionError("That file format is not supported.")

    try:
        with zipfile.ZipFile(path) as archive:
            members = archive.infolist()
            if len(members) > 10000:
                raise ConversionError("The document contains too many internal files.")
            if sum(member.file_size for member in members) > MAX_ARCHIVE_BYTES:
                raise ConversionError("The expanded document is too large to process safely.")
            names = set(archive.namelist())
            if not all(name in names for name in required_files[extension]):
                raise ConversionError(f"The file is not a valid {extension.upper()} document.")
            content_types = archive.read("[Content_Types].xml")
            main_document = archive.read(required_files[extension][1])
            if len(content_types) > MAX_XML_BYTES or len(main_document) > MAX_XML_BYTES:
                raise ConversionError("The document contains an oversized internal file.")
            ElementTree.fromstring(content_types)
            ElementTree.fromstring(main_document)
            if archive.testzip() is not None:
                raise ConversionError("The document archive is damaged.")
    except (zipfile.BadZipFile, zipfile.LargeZipFile, ElementTree.ParseError, KeyError) as error:
        raise ConversionError(f"The file is damaged or is not a valid {extension.upper()} document.") from error


def require_package(module_name: str, package_name: str):
    try:
        return __import__(module_name, fromlist=[""])
    except ImportError as error:
        raise ConversionError(
            f"Missing Python package {package_name}. Install the packages listed in requirements.txt."
        ) from error


def read_pdf_pages(source: Path):
    pdf_module = require_package("pypdf", "pypdf")
    try:
        reader = pdf_module.PdfReader(str(source), strict=False)
        if reader.is_encrypted:
            raise ConversionError("Password-protected PDF files are not supported.")
        if not reader.pages:
            raise ConversionError("The PDF does not contain any pages.")
        if len(reader.pages) > MAX_PDF_PAGES:
            raise ConversionError(f"PDF files are limited to {MAX_PDF_PAGES} pages.")

        pages = [page.extract_text() or "" for page in reader.pages]
    except ConversionError:
        raise
    except Exception as error:
        raise ConversionError("Could not read the PDF. The file may be damaged or password-protected.") from error

    extracted_size = sum(len(page.encode("utf-8")) for page in pages)
    if extracted_size > MAX_EXTRACTED_TEXT_BYTES:
        raise ConversionError("The extracted text is too large to convert.")
    if not any(page.strip() for page in pages):
        raise ConversionError("No selectable text was found. Scanned PDFs require OCR, which is not enabled.")

    return pages


def pdf_to_docx(source: Path, destination: Path) -> None:
    document_module = require_package("docx", "python-docx")
    shared_module = require_package("docx.shared", "python-docx")
    pages = read_pdf_pages(source)
    paragraph_count = sum(1 for page in pages for line in page.splitlines() if line.strip())
    if paragraph_count > 20000:
        raise ConversionError("The PDF contains too many text lines to convert in one document.")

    document = document_module.Document()
    normal_style = document.styles["Normal"]
    normal_style.font.name = "Arial"
    normal_style.font.size = shared_module.Pt(10)

    for page_index, page_text in enumerate(pages):
        if page_index > 0 and page_text.strip():
            document.add_page_break()
        for line in page_text.splitlines():
            if line.strip():
                paragraph = document.add_paragraph(line.rstrip())
                paragraph.paragraph_format.space_after = shared_module.Pt(2)

    document.save(destination)


def read_docx_content(source: Path):
    document_module = require_package("docx", "python-docx")
    paragraph_module = require_package("docx.text.paragraph", "python-docx")
    table_module = require_package("docx.table", "python-docx")
    document = document_module.Document(str(source))
    content = []

    for child in document.element.body.iterchildren():
        if child.tag.endswith("}p"):
            paragraph = paragraph_module.Paragraph(child, document)
            value = paragraph.text.strip()
            if value:
                is_heading = paragraph.style is not None and paragraph.style.name.casefold().startswith("heading")
                content.append((is_heading, value))
        elif child.tag.endswith("}tbl"):
            table = table_module.Table(child, document)
            for row in table.rows:
                value = " | ".join(cell.text.strip().replace("\n", " ") for cell in row.cells).strip(" |")
                if value:
                    content.append((False, value))

    return content


def docx_to_pptx(source: Path, destination: Path) -> None:
    presentation_module = require_package("pptx", "python-pptx")
    utility_module = require_package("pptx.util", "python-pptx")
    content = read_docx_content(source)
    if not content:
        raise ConversionError("No text or tables were found in the Word document.")

    title_index = next((index for index, (is_heading, _) in enumerate(content) if is_heading), 0)
    presentation_title = content[title_index][1]
    presentation = presentation_module.Presentation()

    title_slide = presentation.slides.add_slide(presentation.slide_layouts[0])
    title_slide.shapes.title.text = presentation_title[:180]
    subtitle = title_slide.placeholders[1]
    subtitle.text = "Generated from a Word document"

    slide_title = "Key points"
    bullet_items = []

    def add_content_slide(title, items):
        if len(presentation.slides) >= MAX_SLIDES:
            raise ConversionError(f"The document would create more than {MAX_SLIDES} slides.")
        slide = presentation.slides.add_slide(presentation.slide_layouts[1])
        slide.shapes.title.text = title[:100]
        text_frame = slide.placeholders[1].text_frame
        text_frame.clear()
        text_frame.word_wrap = True
        for index, item in enumerate(items):
            paragraph = text_frame.paragraphs[0] if index == 0 else text_frame.add_paragraph()
            paragraph.text = item[:400]
            paragraph.level = 0
            paragraph.font.size = utility_module.Pt(19)

    def flush_slide(title, items):
        if items:
            add_content_slide(title, items)

    for index, (is_heading, value) in enumerate(content):
        if index == title_index:
            continue
        if is_heading:
            flush_slide(slide_title, bullet_items)
            slide_title = value
            bullet_items = []
            continue

        chunks = textwrap.wrap(value, width=220, break_long_words=True, break_on_hyphens=False) or [value]
        for chunk in chunks:
            if len(bullet_items) >= 5:
                add_content_slide(slide_title + " (continued)", bullet_items)
                bullet_items = []
            bullet_items.append(chunk)

    flush_slide(slide_title, bullet_items)
    presentation.save(destination)


def pdf_to_pptx(source: Path, destination: Path) -> None:
    presentation_module = require_package("pptx", "python-pptx")
    utility_module = require_package("pptx.util", "python-pptx")
    pages = read_pdf_pages(source)
    presentation = presentation_module.Presentation()
    slide_layout = presentation.slide_layouts[1]

    for page_number, page_text in enumerate(pages, start=1):
        slide = presentation.slides.add_slide(slide_layout)
        slide.shapes.title.text = f"Page {page_number}"
        text_frame = slide.placeholders[1].text_frame
        text_frame.clear()
        text_frame.word_wrap = True
        lines = [line.strip() for line in page_text.splitlines() if line.strip()]
        if not lines:
            text_frame.text = "No selectable text was found on this page."
            continue

        for line_number, line in enumerate(lines):
            for chunk in textwrap.wrap(line, width=180, break_long_words=True, break_on_hyphens=False) or [line]:
                if len(text_frame.paragraphs) > 24:
                    raise ConversionError(
                        f"Page {page_number} has too much text to fit on one PowerPoint slide."
                    )
                paragraph = text_frame.paragraphs[0] if line_number == 0 and not text_frame.paragraphs[0].text else text_frame.add_paragraph()
                paragraph.text = chunk[:400]
                paragraph.font.size = utility_module.Pt(16)

        if len(presentation.slides) > MAX_SLIDES:
            raise ConversionError(f"PDF-to-PowerPoint is limited to {MAX_SLIDES} slides.")

    if not presentation.slides:
        raise ConversionError("No selectable text was found. Scanned PDFs require OCR, which is not enabled.")
    presentation.save(destination)


def pptx_to_docx(source: Path, destination: Path) -> None:
    presentation_module = require_package("pptx", "python-pptx")
    document_module = require_package("docx", "python-docx")
    presentation = presentation_module.Presentation(str(source))
    if not presentation.slides:
        raise ConversionError("The PowerPoint file does not contain any slides.")
    if len(presentation.slides) > MAX_SLIDES:
        raise ConversionError(f"PowerPoint files are limited to {MAX_SLIDES} slides.")

    document = document_module.Document()
    extracted_characters = 0

    for slide_number, slide in enumerate(presentation.slides, start=1):
        if slide_number > 1:
            document.add_page_break()

        title_shape = slide.shapes.title
        title_text = title_shape.text.strip() if title_shape is not None else ""
        if title_text:
            document.add_heading(title_text, level=1)
            extracted_characters += len(title_text)
        else:
            document.add_heading(f"Slide {slide_number}", level=1)

        for shape in slide.shapes:
            if title_shape is not None and shape.shape_id == title_shape.shape_id:
                continue
            if shape.has_text_frame:
                for paragraph in shape.text_frame.paragraphs:
                    text = paragraph.text.strip()
                    if not text:
                        continue
                    style = "List Bullet" if paragraph.level > 0 else None
                    document.add_paragraph(text, style=style)
                    extracted_characters += len(text)
            elif shape.has_table:
                table = shape.table
                word_table = document.add_table(rows=len(table.rows), cols=len(table.columns))
                word_table.style = "Table Grid"
                for row_index, row in enumerate(table.rows):
                    for column_index, cell in enumerate(row.cells):
                        word_table.cell(row_index, column_index).text = cell.text
                        extracted_characters += len(cell.text)
            if extracted_characters > MAX_EXTRACTED_TEXT_BYTES:
                raise ConversionError("The extracted presentation text is too large to convert.")

    if extracted_characters == 0:
        raise ConversionError("No editable text or tables were found in the PowerPoint presentation.")
    document.save(destination)


def main(arguments) -> int:
    if len(arguments) < 2:
        raise ConversionError("A conversion mode is required.")

    mode = arguments[1]
    if mode == "validate" and len(arguments) == 4:
        validate_document(Path(arguments[2]), arguments[3])
        return 0
    conversions = {
        "pdf-to-docx": pdf_to_docx,
        "pdf-to-pptx": pdf_to_pptx,
        "docx-to-pptx": docx_to_pptx,
        "pptx-to-docx": pptx_to_docx,
    }
    if mode in conversions and len(arguments) == 4:
        conversions[mode](Path(arguments[2]), Path(arguments[3]))
        return 0
    if mode == "docx-to-pptx" and len(arguments) == 4:
        docx_to_pptx(Path(arguments[2]), Path(arguments[3]))
        return 0

    raise ConversionError("The requested conversion mode or its arguments are not supported.")


if __name__ == "__main__":
    try:
        raise SystemExit(main(sys.argv))
    except ConversionError as error:
        print(str(error), file=sys.stderr)
        raise SystemExit(1) from error
