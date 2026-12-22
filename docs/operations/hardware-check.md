# Hardware check: receipt printer and barcode scanner

Nobody has run these checks on real devices yet. Do them once per branch, with the printer and scanner that branch will use, before the shop relies on the point of sale. Plan on about 20 minutes.

Open **Point of Sale** and choose **Hardware check** (`/pos/hardware`). It has a scanner test box and test printouts at each paper size, so none of this needs a real sale.

## What you need

- The receipt printer, with paper loaded, connected to the computer you will use at the counter. Note whether it is 58 mm or 80 mm.
- The barcode scanner, connected to the same computer.
- One product in the catalog with a barcode (Catalog, Products). A printed or stuck-on barcode from a real item is best.
- A browser that can print to that printer. Chrome or Edge on the counter computer is the tested choice.

## 1. Barcode scanner

The system expects a scanner that types like a keyboard and presses Enter after each code. That is the default for almost every USB and Bluetooth scanner.

1. On the hardware check page, click the scanner box and scan any barcode.
2. The box should show the code and the words "Enter received". If it shows the code but no Enter, the scanner is not set to add an Enter after the code. The scanner's manual has a setup barcode for "add Enter suffix" or "CR suffix".
3. Scan a code from a catalog product at the point of sale. The product should drop straight into the cart with quantity 1. Scan it again and the quantity should go to 2.
4. Scan a code that is not in the catalog. Nothing should be added, and the search box should keep the code.
5. Scan fast, three items in a row. All three should land in the cart.

If characters come out wrong (letters where there should be digits, or a different layout), the scanner is using another keyboard layout. Set it to US layout.

## 2. Receipt printing

1. On the hardware check page, choose the size that matches the printer (58 mm or 80 mm) and click **Print test**.
2. In the browser print dialog choose the receipt printer. Set **Margins** to **None** or **Default**, **Scale** to **100%**, and turn **Headers and footers** off.
3. Check the printout:
    - The ruler line at the top and bottom reaches both edges of the paper without being cut off.
    - The text is readable and not squeezed into a narrow strip in the middle.
    - The paper cuts (or can be torn) just after the last line, with no long blank tail.
    - The sample barcode is solid black and white with no gaps.
4. Scan the printed sample barcode with the scanner. It should read back exactly the number printed beneath it. A barcode that will not scan usually means the print is too light or too small. Raise the printer's density setting.
5. Make a small test sale and print its receipt at the same size. Check the business name, items, totals, change and the footer.
6. Print the same receipt again. The copy must carry the word **REPRINT**, and the transaction must show it was reprinted.
7. Print an invoice (A4) on a normal printer if the shop uses them.

### Printing without the dialog

For a counter that prints every receipt, start Chrome with `--kiosk-printing` and set the receipt printer as the default printer. Receipts then print as soon as you click Print. This is a browser setting. The system does nothing special for it.

## 3. Cash drawer

The system does not open a cash drawer. If the drawer is wired to the receipt printer, the printer's own settings decide whether it opens when a receipt prints. That is a printer setting, not an app setting.

## Record the result

For each branch, write down: the printer model and paper size, the scanner model, the date, who checked, and anything that needed a setting change. Keep it with the branch's notes. If a check fails and the cause is not a device setting, report it with a photo of the printout.
