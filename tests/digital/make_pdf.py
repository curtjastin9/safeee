import sys; from PIL import Image
src, dst, n = sys.argv[1], sys.argv[2], int(sys.argv[3])
im = Image.open(src).convert('RGB'); im.save(dst, 'PDF', resolution=150.0, save_all=True, append_images=[im.copy() for _ in range(n - 1)])
