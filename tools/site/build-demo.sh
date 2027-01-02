#!/bin/sh
# Turns the recording made by record-demo.sh into the demo GIF: 800 px wide, 8 frames a second
# and a 48-colour palette, which keeps the twenty-odd seconds around 2 MB so the page loads quickly.
# Needs ffmpeg.  Usage: sh tools/site/build-demo.sh recording.webm demo.gif
set -eu

in=${1:?usage: build-demo.sh recording.webm demo.gif}
out=${2:?usage: build-demo.sh recording.webm demo.gif}

# Skip the first half second, before the page has painted.
ffmpeg -loglevel error -y -ss 0.5 -i "$in" \
  -filter_complex "fps=8,scale=800:-1:flags=lanczos,split[s0][s1];\
[s0]palettegen=max_colors=48:stats_mode=diff[p];\
[s1][p]paletteuse=dither=none:diff_mode=rectangle" \
  -loop 0 "$out"
ls -l "$out"
