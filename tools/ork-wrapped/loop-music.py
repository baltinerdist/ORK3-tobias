#!/usr/bin/env python3
"""Stretch a music track to about a given length, looping where it matches itself.

    python3 loop-music.py track.mp3 295 build/music.wav

Repeats a middle stretch, joined on the beat with a short crossfade, and keeps the
track's own opening and ending. Prints the exact length it made, which can differ
from the target by a few seconds. Needs numpy and ffmpeg.
"""
import subprocess
import sys

import numpy as np

src, target, dst = sys.argv[1], float(sys.argv[2]), sys.argv[3]
SR, HOP, FADE = 44100, 441, int(44100 * 0.6)  # 10 ms feature frames, 0.6 s crossfade
raw = subprocess.run(['ffmpeg', '-v', 'error', '-i', src, '-ac', '2', '-ar', str(SR), '-f', 'f32le', '-'],
                     capture_output=True, check=True).stdout
x = np.frombuffer(raw, np.float32).reshape(-1, 2)
mono = x.mean(1)

# Where the music really ends, ignoring trailing near-silence.
end = min(len(x), int(np.flatnonzero(np.abs(mono) > 0.004)[-1]) + SR // 4)
if target * SR <= end:
    sys.exit('The track is already long enough.')

# Log spectrum in 48 log-spaced bands, normalised per band.
n = (len(mono) - 4096) // HOP
win = np.hanning(4096)
edges = np.unique(np.geomspace(4, 1400, 49).astype(int))
feat = np.array([np.log1p(50 * np.add.reduceat(np.abs(np.fft.rfft(win * mono[i * HOP:i * HOP + 4096]))[:1400], edges[:-1]))
                 for i in range(n)])
feat = (feat - feat.mean(0)) / (feat.std(0) + 1e-6)

best = None
need = target - end / SR
half = 300  # compare 3 s either side of a join
for loops in range(1, 9):
    for lag in range(int((need / loops - 3 / loops) * 100), int((need / loops + 3 / loops) * 100)):
        if lag < 2500 or lag > n - 2400:  # loops under 25 s sound repetitive
            continue
        d = ((feat[lag:] - feat[:-lag]) ** 2).mean(1)
        c = np.concatenate([[0], np.cumsum(d)])
        score = (c[2 * half:] - c[:-2 * half]) / (2 * half)  # index i: the join sits at i + half + lag
        score = score[1500:]  # never loop back into the quiet opening
        if len(score):
            i = int(score.argmin())
            cost = float(score[i]) + 0.1 * loops  # favour fewer, longer loops
            if best is None or cost < best[0]:
                best = (cost, float(score[i]), loops, lag, i + 1500 + half + lag)
if best is None:
    sys.exit('No loop fits that length; try a different target or track.')
_, score, loops, lag, join = best
j, s = join * HOP, (join - lag) * HOP
# Fine-tune the join to the waveform, within 15 ms.
ref, r = mono[j - SR // 2:j + SR // 2], int(SR * 0.015)
s += max(range(-r, r + 1), key=lambda o: float(ref @ mono[s + o - SR // 2:s + o + SR // 2]))

t = np.linspace(0, np.pi / 2, FADE)[:, None]
blend = x[j:j + FADE] * np.cos(t) + x[s:s + FADE] * np.sin(t)
out = [x[:j]]
for k in range(loops):
    out += [blend, x[s + FADE:(j if k < loops - 1 else end)]]
y = np.concatenate(out)
subprocess.run(['ffmpeg', '-v', 'error', '-y', '-f', 'f32le', '-ar', str(SR), '-ac', '2', '-i', '-', '-c:a', 'pcm_f32le', dst],
               input=y.astype(np.float32).tobytes(), check=True)
print(f'{len(y) / SR:.2f}s: plays to {j / SR:.2f}s, back to {s / SR:.2f}s, {loops} time(s); mismatch {score:.2f} (random joins score about 2)')
