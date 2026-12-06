"""Writes the PDF fixtures of the PdfSplitter tests: python3 generate-pdfs.py (needs reportlab and pypdf)."""
from reportlab.pdfgen import canvas
from pypdf import PdfReader, PdfWriter


def write_text_pdf(path):
    pdf = canvas.Canvas(path)
    page_one = [
        (780, "Anna lives in Utrecht and works at the inter-"),
        (765, "national office of a small record label."),
        (720, "She moved there in 2020."),
    ]
    for y, line in page_one:
        pdf.drawString(72, y, line)
    pdf.showPage()
    pdf.drawString(72, 780, "Plans for next year include")
    pdf.drawString(72, 765, "a trip to Lisbon.")
    pdf.showPage()
    pdf.save()


def write_image_only_pdf(path):
    pdf = canvas.Canvas(path)
    pdf.rect(72, 600, 200, 100, fill=1)
    pdf.showPage()
    pdf.save()


def write_encrypted_pdf(source, path):
    writer = PdfWriter()
    for page in PdfReader(source).pages:
        writer.add_page(page)
    writer.encrypt("secret")
    with open(path, "wb") as handle:
        writer.write(handle)


write_text_pdf("two-pages.pdf")
write_image_only_pdf("image-only.pdf")
write_encrypted_pdf("two-pages.pdf", "encrypted.pdf")
