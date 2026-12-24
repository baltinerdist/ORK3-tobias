# ORK Wrapped

Renders a year-in-review video (1080x1920, 30fps MP4) from `story.json`. Every word and number in the video lives in that file.

```
node tools/ork-wrapped/render.js                 # the video: build/ork-wrapped.mp4
node tools/ork-wrapped/render.js --sheet         # one still per slide: build/sheet.png
node tools/ork-wrapped/render.js --serve         # live preview at http://127.0.0.1:8123/
node tools/ork-wrapped/render.js --audio x.mp3   # add a music track
node tools/ork-wrapped/render.js --story x.json  # use another story file
```

Needs Playwright with Chromium, and ffmpeg on the PATH.

## Filling in numbers

Anything still empty is left out of the video, so a missing number never shows as a zero.

- `"value": null`: waiting for a number. On a release slide only that stat is hidden; on a `number` slide the whole slide is.
- `"items": []`: waiting for a list. The slide is hidden.
- `"source"`: where a release stat comes from, as Release > Feature > Metric on the admin Release Utilization report. It is a note only and is never shown.

`rank` items take `{"name": "...", "note": "...", "value": 123}` (`note` and `value` optional, five fit well). `names` items are plain strings, and the big number is the length of the list.

`section` is a chapter card. `facts` is a headline over two to four `{"value", "label", "note"}` entries whose values are text, shown exactly as written. Add `"grid": true` for up to eight in two columns, each with an optional `kicker`. Both take an `icon` name from `ICONS` in `index.html`.

## Music shorter than the video

`--audio` simply restarts a short track. For a clean loop, stretch it first, then set the closing slide's `seconds` so the video matches the length it prints (needs numpy):

```
python3 tools/ork-wrapped/loop-music.py track.mp3 295 tools/ork-wrapped/build/music.wav
```
