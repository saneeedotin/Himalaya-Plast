"""Local PO transcription. Only emits suggestions for a human-reviewed draft."""
import json
import re
import sys
import unicodedata
from datetime import datetime
from decimal import Decimal
from pathlib import Path


def rows(words, tolerance):
    result = []
    for x, y, text in sorted(words, key=lambda w: w[1]):
        if not result or y - result[-1][0] > tolerance:
            result.append((y, []))
        result[-1][1].append((x, text))
    return "\n".join(" ".join(t for x, t in sorted(line)) for y, line in result)


def pdf_text(page):
    # Group characters by baseline. PDF drawing order can separate header labels
    # from their values and split the prefix from the rest of the PO number.
    text = page.get_textpage()
    if text.count_chars() > 40000:
        raise ValueError("Page too large")
    words = []
    chars = []
    last = None
    for i in range(text.count_chars()):
        c = text.get_text_range(i, 1)
        x, y, right, _ = text.get_charbox(i)
        if chars and (c.isspace() or abs(y - last[1]) > 3 or x - last[0] > 3 or x < last[0] - 4):
            words.append((start, -baseline, "".join(chars)))
            chars = []
        if c.isprintable() and not c.isspace():
            if not chars:
                start, baseline = x, y
            chars.append(c)
            last = right, y
    if chars:
        words.append((start, -baseline, "".join(chars)))
    return rows(words, 3)


def read(path, pdf):
    from PIL import Image, ImageOps
    engine = None

    def scan(img):
        nonlocal engine
        import numpy as np
        from rapidocr_onnxruntime import RapidOCR
        if engine is None:
            engine = RapidOCR(intra_op_num_threads=2, inter_op_num_threads=1)
        img.thumbnail((1900, 1900))
        data, _ = engine(np.asarray(img.convert("RGB"))[:, :, ::-1].copy())
        # Correct small camera skew when grouping the detected words.
        from statistics import median
        slopes = [(box[1][1]-box[0][1])/(box[1][0]-box[0][0])
                  for box, _, _ in data or [] if box[1][0]-box[0][0] > img.width*.14]
        skew = median(slopes) if slopes else 0
        words = [(box[0][0], (box[0][1] + box[2][1] - skew*(box[0][0]+box[2][0])) / 2, value)
                 for box, value, score in (data or [])]
        return rows(words, max(6, img.height * .014))

    if not pdf:
        with Image.open(path) as img:
            if img.width * img.height > 24000000:
                raise ValueError("Image too large")
            return [scan(ImageOps.exif_transpose(img))], True
    import pypdfium2 as pdfium
    pages = []
    used_ocr = False
    with pdfium.PdfDocument(str(path)) as doc:
        if not 1 <= len(doc) <= 8:
            raise ValueError("Expected one to eight pages")
        for page in doc:
            text = pdf_text(page)
            if len(text.strip()) < 100:
                used_ocr = True
                text = scan(page.render(scale=1700/max(page.get_size())).to_pil())
            pages.append(text)
    return pages, used_ocr


def parse(pages, ocr):
    text = unicodedata.normalize("NFKC", "\n".join(pages))
    header = text[:1600]
    def first(pattern):
        match = re.search(pattern, header, re.I | re.M)
        return match[1].strip() if match else ""

    def date(label):
        value = first(label + r"\s*[:.-]?\s*(\d{1,2}[-./]\w{1,3}[-./]\d{4})")
        for form in ("%d-%m-%Y", "%d-%b-%Y"):
            try:
                return datetime.strptime(re.sub(r"[./]", "-", value), form).date().isoformat()
            except ValueError:
                pass
        return ""

    warnings = []
    if ocr:
        warnings.append("Photo or scan. Check handwriting, product sides, dates and all figures against the original.")
    is_po = re.search(r"purchase\s*order", header, re.I)
    invoice_heading = re.search(r"tax\s*invoice|e-invoice", header[:250], re.I)
    invoice_fields = re.search(r"invoice\s*(?:no\.?|number|#)", header, re.I)
    if invoice_heading or (not is_po and invoice_fields):
        return {"wrong_type": True}
    if not is_po:
        warnings.append("Document type unclear. Verify that this is a customer purchase order.")
    number = first(r"(?:document|purchase\s*order|p\.?\s*o\.?|order)\s*(?:no\.?|number|#)\s*:?\s*([A-Z0-9/-]+(?:[ \t]+\d{4,})?)")
    gstins = list(dict.fromkeys(re.findall(r"\b\d{2}[A-Z]{5}\d{4}[A-Z]\wZ\w", header.upper())))
    terms = first(r"payment\s*terms\s*:?\s*([^\n]+)")
    schedule = re.findall(r"(?:RIGHT|LEFT)\s*-\s*\d+\s*-\s*\d+[.-]\d+[.-]\d+", text, re.I)
    if schedule or re.search(r"delivery\s*schedule", text, re.I):
        warnings.append("Delivery schedule in remarks. Resolve multiple dates with the customer before approval.")
    lines = []
    source = text.splitlines()
    # The two common layouts place metres before or after the quantity.
    item_row = re.compile(r"(?:\b(?:met(?:er|re)s?|mtrs?)\s+([\d,.]+)|([\d,.]+)\s*(?:met(?:er|re)s?|mtrs?))\s+₹?\s*([\d,.]+)\s+₹?\s*([\d,.]+)", re.I)
    for index, line in enumerate(source):
        match = item_row.search(line)
        if not match:
            continue
        qty, rate, amount = [v.replace(",", "") for v in (match[1] or match[2], match[3], match[4])]
        if not all(re.fullmatch(r"\d+(?:\.\d+)?", v) for v in (qty, rate, amount)):
            continue
        if abs(Decimal(qty) * Decimal(rate) - Decimal(amount)) > Decimal(".01"):
            warnings.append("Line amount disagrees with quantity × price. Enter the verified quantity.")
            qty = ""
        if re.search(r"\s%(\s|$)", line):
            warnings.append("Missing tax rate. Check the tax breakdown before submitting.")
        nearby = line
        for following in source[index+1:index+4]:
            if item_row.search(following):
                break
            nearby += "\n" + following
        code = re.search(r"item\s*code\s*:\s*([\w/-]+)", nearby, re.I)
        lines.append({"description":line[:match.start()].strip(), "code":code[1] if code else "",
                      "qty":qty, "rate":rate})
    if not lines:
        warnings.append("No reliable item rows found. Enter the items from the document.")
    return {"number":number, "date":date(r"(?:document\s*|order\s*|po\s*)date") or date(r"(?<!delivery )\bdate"),
            "delivery":date(r"delivery\s*date"), "terms":terms, "gstins":gstins,
            "schedule":schedule, "lines":lines, "warnings":warnings, "pages":pages}


def collection(pages, ocr):
    """Only suggest labelled, unambiguous values. Receipt amounts are incremental."""
    text = unicodedata.normalize("NFKC", "\n".join(pages))
    warnings = []
    result = {"pages": pages, "warnings": warnings}
    if ocr:
        warnings.append("Check scanned digits and dates against the original.")

    def unique(label, pattern):
        matches = list(dict.fromkeys(re.findall(pattern, text, re.I | re.M)))
        if len(matches) > 1:
            warnings.append("Multiple " + label + " values. Verify manually.")
        return matches[0] if len(matches) == 1 else ""

    numbers = set(re.findall(r"\b(?:invoice|inv\.?|bill)\s*(?:no\.?|number|#)\s*[:#-]?\s*([A-Z0-9][\w./-]*)", text, re.I))
    if len(numbers) > 1:
        warnings.append("Multiple invoices detected. Use one document per invoice or allocate manually.")
        return result
    result["invoice_no"] = next(iter(numbers), "")
    result["po"] = unique("PO", r"\b(?:purchase order|p\.?o\.?)\s*(?:no\.?|number|#)\s*[:#-]?\s*([\w./-]+)")
    result["order"] = unique("sales order", r"\b(SO-\d{4}-\d+)\b")
    result["note"] = unique("dispatch", r"\b(DN-\d{4}-\d+)\b")
    result["gstins"] = re.findall(r"\b\d{2}[A-Z]{5}\d{4}[A-Z]\wZ\w", text.upper())
    result["reference_no"] = unique("payment reference", r"\b(?:utr|transaction[ \t]*id|receipt[ \t]*no\.?)[ \t]*[:#-]?[ \t]*([\w./-]+)")
    for key, label in (("invoice_date", "invoice date|bill date|dated"), ("due_date", "due date|payment due"),
                       ("received_on", "receipt date|paid on|payment date")):
        value = unique(key.replace("_", " "), r"\b(?:" + label.replace(" ",r"[ \t]*") + r")\s*:?\s*(\d{1,4}[-./ ][a-z0-9]{1,9}[-./ ]\d{2,4})\b")
        for fmt in ("%d-%m-%Y", "%Y-%m-%d", "%d-%b-%Y", "%d-%B-%Y", "%d-%b-%y", "%d-%m-%y"):
            try:
                result[key] = datetime.strptime(re.sub(r"[./ ]", "-", value), fmt).date().isoformat()
                break
            except ValueError:
                continue

    disputed = False

    def money(label):
        nonlocal disputed
        before = len(warnings)
        label = label.replace(" ", r"[ \t]*")
        raw = unique("amount", r"^[ \t]*(?:" + label + r")[ \t:]*(?:INR|Rs\.?|₹)?[ \t]*([\d,]+(?:\.\d{1,2})?)[ \t]*$")
        disputed |= len(warnings) != before
        if raw and re.fullmatch(r"\d+|\d{1,3}(?:,\d{2})*,\d{3}|\d{1,3}(?:,\d{3})+", raw.split(".")[0]):
            return Decimal(raw.replace(",", ""))
        return None

    total = money("grand total|invoice total|invoice value|total amount|net amount|bill amount|total invoice value")
    paid = money("amount paid|total paid|paid amount|total received|paid")
    balance = money("balance due|amount due|outstanding(?: amount)?|balance payable")
    receipt = money("receipt amount|amount received|received amount")
    if total is not None and total > 0:
        result["total"] = str(total)
        if balance is not None and paid is None:
            paid = total - balance
        if paid is not None and 0 <= paid <= total and (balance is None or paid + balance == total):
            result["received"] = str(paid)
        elif paid is not None:
            disputed = True
            warnings.append("Conflicting amounts. Check the billed, received and outstanding figures.")
    if receipt is not None:
        result["receipt"] = str(receipt)
        warnings.append("Receipt amount ₹" + str(receipt) + ". Check prior receipts before confirming the cumulative total.")
    if disputed:
        result.pop("received", None)
        result["disputed"] = True
    if "received" not in result:
        warnings.append("No confirmed cumulative payment. Leave received blank until verified.")
    return result


if __name__ == "__main__":
    reader = collection if sys.argv[3:4] == ["collection"] else parse
    print(json.dumps(reader(*read(Path(sys.argv[1]), sys.argv[2] == "application/pdf"))))
