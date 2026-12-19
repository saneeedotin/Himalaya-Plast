"""Parser regression tests without a database or customer documents."""
import unittest
from read_po import collection, parse


class PurchaseOrders(unittest.TestCase):
    def test_conflicting_amounts_never_suggest_payment(self):
        for lines in ("Paid 300\nAmount Paid 400\nBalance Due 0", "Paid 1000\nBalance Due 200\nOutstanding 600"):
            fields = collection(["Grand Total 1000\n" + lines], False)
            self.assertTrue(fields["disputed"])
            self.assertNotIn("received", fields)

    def test_collection(self):
        doc = "Tax Invoice\nInvoice No: BK-33\nInvoice Date: 01/12/2026\nDue Date: 20-Dec-2026\nSO-2026-00001\nGrand Total ₹ 1,18,000.00"
        fields = collection([doc], False)
        self.assertEqual(fields['invoice_no'], 'BK-33')
        self.assertEqual(fields['order'], 'SO-2026-00001')
        self.assertEqual(fields['total'], '118000.00')
        self.assertEqual(fields['due_date'], '2026-12-20')
        self.assertNotIn('received', fields)
        self.assertEqual(collection([doc+"\nBalance Due 18000"], True)['received'], '100000.00')
        self.assertNotIn('received', collection([doc+"\nAmount Paid 100\nBalance Due 10"], True))
        self.assertNotIn('received', collection([doc+"\nReceipt Amount 500"], True))
        self.assertNotIn('total', collection([doc+"\nInvoice No: BK-34"], True))
        self.assertNotIn('received', collection([doc+"\nAmount Paid -100"], False))
        self.assertEqual(collection(["GrandTotal 15000\nAmountPaid 5000"], True)['received'], '5000')

    def test_lines_and_schedule(self):
        fields = parse([
            "Purchase Order\nDocument No : PO/26 123456\nDocument Date : 14-Dec-2026\n"
            "Delivery Date : 31-Dec-2026\nPayment Terms : 45 days from supply\n"
            "1 GASKET RIGHT 18% METERS 100.000 ₹ 9.100 ₹ 910.00\nItemCode:RG-01\n"
            "2 GASKET LEFT % METERS 200.000 ₹ 9.100 ₹ 1,820.00\nItemCode:LG-01",
            "Delivery schedule\n01.RIGHT-100-18.12.26\n02.LEFT-200-23.12.26",
        ], False)
        self.assertEqual(fields['number'], 'PO/26 123456')
        self.assertEqual(fields['date'], '2026-12-14')
        self.assertEqual(fields['delivery'], '2026-12-31')
        self.assertEqual(fields['terms'], '45 days from supply')
        self.assertEqual([row['code'] for row in fields['lines']], ['RG-01', 'LG-01'])
        self.assertEqual(len(fields['schedule']), 2)
        self.assertTrue(any('Missing tax rate' in w for w in fields['warnings']))

    def test_photo_discrepancy(self):
        fields = parse(["Purchase Order\nOrderNo. ：TEST/26-27 Date ：07-12-2026\n"
                        "Gasket 146000 Meter 7.90 11,06,000.00\nGasket 60000.00Meter 7.90 4,74,000.00"], True)
        self.assertEqual(fields['date'], '2026-12-07')
        self.assertEqual(fields['delivery'], '')
        self.assertEqual([row['qty'] for row in fields['lines']], ['', '60000.00'])

    def test_missing_code_does_not_borrow_next_product(self):
        fields = parse(["Purchase Order\nGASKET RIGHT METERS 10 5 50\n"
                        "GASKET LEFT METERS 10 6 60\nItemCode:LG-01"], False)
        self.assertEqual([row['code'] for row in fields['lines']], ['', 'LG-01'])

    def test_merged_scan_digits_need_manual_entry(self):
        fields = parse(["PURCHASEORDER\nDocument No: 12345678\n"
                        "GASKETRIGHTMETERS100505000\nItem Code:RG-100"], True)
        self.assertEqual(fields['number'], '12345678')
        self.assertFalse(fields['lines'])
        self.assertTrue(any('No reliable item rows' in message for message in fields['warnings']))

    def test_invoice(self):
        for heading in ["TAX INVOICE", "IRN\nAckNo.\nSupplier Invoice No. e-WayBill No.Dated"]:
            self.assertTrue(parse([heading], True)['wrong_type'])

    def test_cropped_order(self):
        result = parse(["Delivery date: 01/02/2027"], True)
        self.assertFalse(result['date'])
        self.assertFalse(result['lines'])
        self.assertTrue(result['warnings'])


if __name__ == '__main__':
    unittest.main()
