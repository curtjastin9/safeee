"""Builds test screenshots (Digital ID look-alikes with REAL QR codes) and a few quality-gate edge cases. Test data only."""
import json, os, sys
from PIL import Image, ImageDraw, ImageFont, ImageFilter
import qrcode
D = os.path.join(os.path.dirname(__file__), 'fixtures')
F = '/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf'; FB = '/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf'
pl = json.load(open(f'{D}/payloads.json'))

def qr_img(data, box=8):
    q = qrcode.QRCode(error_correction=qrcode.constants.ERROR_CORRECT_M, box_size=box, border=3); q.add_data(data); q.make(fit=True)
    return q.make_image(fill_color='black', back_color='white').convert('RGB')

def screen(w, h, qr=None, dark=False, name='JUAN DELA CRUZ', num='1234-5678-9012-3456', qrsize=360):
    bg = (18, 20, 26) if dark else (255, 255, 255); fg = (240, 240, 240) if dark else (20, 24, 40)
    im = Image.new('RGB', (w, h), bg); d = ImageDraw.Draw(im)
    d.rectangle([0, 0, w, 90], fill=(0, 56, 168)); d.text((40, 28), 'ePhilID  -  Philippine Identification System', font=ImageFont.truetype(FB, 34), fill=(255, 255, 255))
    d.rectangle([40, 150, w - 40, 150 + int(w * 0.62)], outline=(0, 56, 168), width=4)
    y = 190
    for lab, val in [('Surname / Given Names', name), ('PhilSys Card Number', num), ('Date of Birth', 'JANUARY 01, 1990'), ('Sex', 'MALE'), ('Address', 'BLK 1 LOT 2 SAMPAGUITA ST QUEZON CITY')]:
        d.text((70, y), lab, font=ImageFont.truetype(F, 26), fill=(110, 110, 120)); d.text((70, y + 34), val, font=ImageFont.truetype(FB, 36), fill=fg); y += 120
    if qr is not None:
        q = qr_img(qr).resize((qrsize, qrsize), Image.NEAREST); im.paste(q, (w // 2 - qrsize // 2, y + 40))
    return im

def save(im, n, **kw): im.save(f'{D}/{n}', **kw)
# Scenario images: 1080x2400 (ratio 2.22) phone screenshots
save(screen(1080, 2400, pl['signed_ok']), 'ephilid_signed_ok.png')
save(screen(1080, 2400, pl['signed_mismatch']), 'ephilid_signed_mismatch.png')
save(screen(1080, 2400, pl['signed_forged']), 'ephilid_signed_forged.png')
save(screen(1080, 2400, pl['plain_url']), 'ephilid_plain_url.png')
save(screen(1080, 2400, pl['plain_text']), 'ephilid_plain_text.png')
save(screen(1080, 2400, None), 'ephilid_no_qr.png')
save(screen(1080, 2340, pl['signed_ok'], dark=True), 'ephilid_dark_mode.png')
save(screen(1170, 2532, pl['signed_ok'], qrsize=300), 'ephilid_iphone_small_qr.png')
# unreadable QR: heavily blurred
im = screen(1080, 2400, pl['signed_ok']).filter(ImageFilter.GaussianBlur(14)); save(im, 'ephilid_blurry_qr.png')
# whole-image blur (quality gate)
save(screen(1080, 2400, None).filter(ImageFilter.GaussianBlur(10)), 'blurry_whole.png')
# flat/blank
save(Image.new('RGB', (1080, 2400), (255, 255, 255)), 'blank.png')
# stitched strip (ratio 3.3)
save(screen(1080, 3560, pl['signed_ok']), 'strip_3_3.png')
# card-shaped digital download, JPEG
save(screen(1011, 638, None).convert('RGB'), 'ephilid_card_download.jpg', quality=92)
# "edited" JPEG with Photoshop in EXIF Software + same as PNG with tEXt
from PIL.PngImagePlugin import PngInfo
meta = PngInfo(); meta.add_text('Software', 'Adobe Photoshop 25.0'); save(screen(1080, 2400, pl['signed_ok']), 'ephilid_edited_png.png', pnginfo=meta)
ex = Image.Exif(); ex[0x0131] = 'Adobe Photoshop 25.0'; save(screen(1080, 2400, pl['signed_ok']), 'ephilid_edited.jpg', quality=92, exif=ex.tobytes())
# physical-card-like photo (for regression): 1600x1000 with noise-ish texture
import random; random.seed(3)
card = Image.new('RGB', (1600, 1010), (230, 225, 205)); d = ImageDraw.Draw(card)
for i in range(4000): x, y = random.randrange(1600), random.randrange(1010); d.point((x, y), fill=(random.randrange(120, 255),) * 3)
for i, t in enumerate(['REPUBLIC OF THE PHILIPPINES', 'DRIVER LICENSE', 'DELA CRUZ, JUAN', 'N01-12-345678']): d.text((80, 100 + i * 120), t, font=ImageFont.truetype(FB, 52), fill=(20, 20, 60))
ex2 = Image.Exif(); ex2[0x010F] = 'Samsung'; ex2[0x0110] = 'SM-S911B'; card.save(f'{D}/physical_card.jpg', quality=90, exif=ex2.tobytes())
# phone-sized PNG (physical type + screen size)
save(screen(1080, 2400, None), 'screen_for_physical.png')
print('fixtures ok', len(os.listdir(D)))
