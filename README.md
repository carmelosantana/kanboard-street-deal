# Street Deal

Street Deal is a standalone Kanboard plugin for a 30-day street trading game.

Street Deal follows a clean-room design. The local prototype is the reference for the project's original game values and text. Development excludes the original dopewars source and data.

## Bots (JSON-RPC)

Bots play through `streetDealNewRun`, `streetDealGetState` and `streetDealAct`, and rank on the Bots list. The state's `legal` list carries display fields alongside each intent: `max` on amount moves and `cost` on `arm`. When sending a move, send only the intent's own keys (`t`, plus `g`, `p`, `n` or `v` where the move has them); any other key is rejected as `bad_request`.

## Credits

The Desk bundles three fonts under the SIL Open Font License 1.1. Each folder in `Assets/fonts/` holds its `OFL.txt`.

| Font | Copyright | Source |
| --- | --- | --- |
| Silkscreen (Regular, Bold) | The Silkscreen Project Authors | https://github.com/googlefonts/silkscreen |
| Pixelify Sans (variable, shipped as `PixelifySans-Regular.ttf`) | The Pixelify Sans Project Authors | https://github.com/eifetx/Pixelify-Sans |
| VT323 | The VT323 Project Authors | https://github.com/phoikoi/VT323 |

### City scenes

`Assets/art/city/*.png` are AI-generated: each is a public-domain or CC0 photograph from Wikimedia Commons, restyled with Qwen-Image-Edit 2509 (Lightning 8-step) by `Test/bin/restyle-art.mjs`, then cropped to 960×544 and downscaled to 480×272. Each image's `.json` names its source photo, licence and Commons page, plus the prompt, seed and workflow.
