#!/bin/sh
# Test-only QR decoder (OpenCV) used through SAFETRADE_QR_DECODER; production uses zbarimg.
exec python3 -c '
import sys, cv2
im = cv2.imread(sys.argv[1])
d = cv2.QRCodeDetector()
t, pts, _ = d.detectAndDecode(im)
if not t: sys.exit(1)
sys.stdout.write(t)
' "$1"
