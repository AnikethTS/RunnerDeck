#!/bin/sh
# Rebuilds docs/screenshots/demo.gif from the four dashboard screenshots the
# end-to-end suite keeps current in docs/screenshots. Each frame is the top
# 1280x800 of the screenshot, scaled to 960x600, with a short cross-fade.
# Needs ffmpeg. Run from the repository root:  sh tools/site/build-demo.sh
set -eu

shots=docs/screenshots
out=$shots/demo.gif
tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT

i=0
for name in dashboard live-log add-runner settings; do
  i=$((i + 1))
  ffmpeg -loglevel error -y -i "$shots/$name.png" \
    -vf "crop=1280:800:0:0,scale=960:600:flags=lanczos" "$tmp/$i.png"
done

# 3.2 s per screen, 0.6 s cross-fades, looping back to the first screen.
ffmpeg -loglevel error -y \
  -loop 1 -t 3.2 -i "$tmp/1.png" -loop 1 -t 3.2 -i "$tmp/2.png" \
  -loop 1 -t 3.2 -i "$tmp/3.png" -loop 1 -t 3.2 -i "$tmp/4.png" \
  -loop 1 -t 3.2 -i "$tmp/1.png" \
  -filter_complex "\
[0][1]xfade=transition=fade:duration=0.6:offset=2.6[a];\
[a][2]xfade=transition=fade:duration=0.6:offset=5.2[b];\
[b][3]xfade=transition=fade:duration=0.6:offset=7.8[c];\
[c][4]xfade=transition=fade:duration=0.6:offset=10.4,fps=10,split[s0][s1];\
[s0]palettegen=max_colors=96:stats_mode=diff[p];\
[s1][p]paletteuse=dither=bayer:bayer_scale=5:diff_mode=rectangle" \
  -loop 0 "$out"
ls -l "$out"
