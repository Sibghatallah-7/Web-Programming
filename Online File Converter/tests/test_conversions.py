import tempfile
import unittest
from pathlib import Path
import sys

from docx import Document
from pptx import Presentation

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))
import convert_documents


def create_text_pdf(path: Path, text: str) -> None:
    encoded_text = text.encode("ascii")
    stream = b"BT /F1 14 Tf 50 700 Td (" + encoded_text + b") Tj ET"
    objects = [
        b"<< /Type /Catalog /Pages 2 0 R >>",
        b"<< /Type /Pages /Kids [3 0 R] /Count 1 >>",
        b"<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] "
        b"/Resources << /Font << /F1 4 0 R >> >> /Contents 5 0 R >>",
        b"<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>",
        b"<< /Length " + str(len(stream)).encode("ascii") + b" >>\nstream\n"
        + stream
        + b"\nendstream",
    ]
    pdf = bytearray(b"%PDF-1.4\n")
    offsets = [0]
    for object_number, body in enumerate(objects, start=1):
        offsets.append(len(pdf))
        pdf.extend(
            str(object_number).encode("ascii")
            + b" 0 obj\n"
            + body
            + b"\nendobj\n"
        )

    xref_offset = len(pdf)
    pdf.extend(b"xref\n0 " + str(len(offsets)).encode("ascii") + b"\n")
    pdf.extend(b"0000000000 65535 f \n")
    for offset in offsets[1:]:
        pdf.extend(f"{offset:010d} 00000 n \n".encode("ascii"))

    pdf.extend(
        b"trailer\n<< /Size "
        + str(len(offsets)).encode("ascii")
        + b" /Root 1 0 R >>\nstartxref\n"
        + str(xref_offset).encode("ascii")
        + b"\n%%EOF\n"
    )
    path.write_bytes(pdf)


def create_docx(path: Path) -> None:
    document = Document()
    document.add_heading("Quarterly plan", level=1)
    document.add_paragraph("Prepare the launch and report progress.")
    table = document.add_table(rows=1, cols=2)
    table.cell(0, 0).text = "Owner"
    table.cell(0, 1).text = "Operations"
    document.save(path)


def create_pptx(path: Path) -> None:
    presentation = Presentation()
    slide = presentation.slides.add_slide(presentation.slide_layouts[1])
    slide.shapes.title.text = "Quarterly plan"
    slide.placeholders[1].text = "Prepare the launch."
    table = slide.shapes.add_table(1, 2, 0, 0, 4000000, 1000000).table
    table.cell(0, 0).text = "Owner"
    table.cell(0, 1).text = "Operations"
    presentation.save(path)


class DocumentConversionTests(unittest.TestCase):
    def setUp(self) -> None:
        self.temporary_directory = tempfile.TemporaryDirectory()
        self.work = Path(self.temporary_directory.name)
        self.pdf_path = self.work / "source.pdf"
        self.docx_path = self.work / "source.docx"
        self.pptx_path = self.work / "source.pptx"
        create_text_pdf(self.pdf_path, "Quarterly plan")
        create_docx(self.docx_path)
        create_pptx(self.pptx_path)

    def tearDown(self) -> None:
        self.temporary_directory.cleanup()

    def test_pdf_to_docx_extracts_selectable_text(self) -> None:
        output = self.work / "pdf.docx"
        convert_documents.pdf_to_docx(self.pdf_path, output)

        text = "\n".join(paragraph.text for paragraph in Document(output).paragraphs)
        self.assertIn("Quarterly plan", text)

    def test_pdf_to_pptx_creates_a_text_slide(self) -> None:
        output = self.work / "pdf.pptx"
        convert_documents.pdf_to_pptx(self.pdf_path, output)

        presentation = Presentation(output)
        self.assertEqual(len(presentation.slides), 1)
        slide_text = "\n".join(
            shape.text
            for shape in presentation.slides[0].shapes
            if shape.has_text_frame
        )
        self.assertIn("Quarterly plan", slide_text)

    def test_docx_to_pptx_creates_a_title_and_content_slide(self) -> None:
        output = self.work / "word.pptx"
        convert_documents.docx_to_pptx(self.docx_path, output)

        presentation = Presentation(output)
        self.assertGreaterEqual(len(presentation.slides), 2)
        text = "\n".join(
            shape.text
            for slide in presentation.slides
            for shape in slide.shapes
            if shape.has_text_frame
        )
        self.assertIn("Quarterly plan", text)
        self.assertIn("Prepare the launch", text)
        self.assertIn("Operations", text)

    def test_pptx_to_docx_extracts_slide_text_and_tables(self) -> None:
        output = self.work / "presentation.docx"
        convert_documents.pptx_to_docx(self.pptx_path, output)

        document = Document(output)
        text = "\n".join(paragraph.text for paragraph in document.paragraphs)
        self.assertIn("Quarterly plan", text)
        self.assertIn("Prepare the launch", text)
        self.assertEqual(document.tables[0].cell(0, 1).text, "Operations")

    def test_pdf_validation_rejects_an_invalid_file(self) -> None:
        invalid_pdf = self.work / "invalid.pdf"
        invalid_pdf.write_bytes(b"")

        with self.assertRaises(convert_documents.ConversionError):
            convert_documents.validate_document(invalid_pdf, "pdf")

    def test_docx_validation_rejects_an_invalid_archive(self) -> None:
        invalid_docx = self.work / "invalid.docx"
        invalid_docx.write_bytes(b"not a DOCX archive")

        with self.assertRaises(convert_documents.ConversionError):
            convert_documents.validate_document(invalid_docx, "docx")


if __name__ == "__main__":
    unittest.main()
