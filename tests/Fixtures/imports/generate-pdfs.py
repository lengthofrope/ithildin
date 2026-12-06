"""Writes the PDF fixtures of the PdfSplitter tests next to this script: python3 generate-pdfs.py (needs reportlab and pypdf)."""
import os

from reportlab.pdfgen import canvas
from pypdf import PdfReader, PdfWriter


def write_text_pdf(path):
    """Write a two-page text PDF whose first page has a word broken after a hyphen."""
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
    """Write a one-page PDF with a filled rectangle and no text layer."""
    pdf = canvas.Canvas(path)
    pdf.rect(72, 600, 200, 100, fill=1)
    pdf.showPage()
    pdf.save()


def write_encrypted_pdf(source, path):
    """Write a copy of the source PDF encrypted with the user password \"secret\"."""
    writer = PdfWriter()
    for page in PdfReader(source).pages:
        writer.add_page(page)
    writer.encrypt("secret")
    with open(path, "wb") as handle:
        writer.write(handle)


here = os.path.dirname(os.path.abspath(__file__))
write_text_pdf(os.path.join(here, "two-pages.pdf"))
write_image_only_pdf(os.path.join(here, "image-only.pdf"))
write_encrypted_pdf(os.path.join(here, "two-pages.pdf"), os.path.join(here, "encrypted.pdf"))
