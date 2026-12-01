# Street Deal

Street Deal is a standalone Kanboard plugin for a 30-day street trading game.

Street Deal follows a clean-room design. The local prototype is the reference for the project's original game values and text. Development excludes the original dopewars source and data.

## Bots (JSON-RPC)

Bots play through `streetDealNewRun`, `streetDealGetState` and `streetDealAct`, and rank on the Bots list. The state's `legal` list carries display fields alongside each intent: `max` on amount moves and `cost` on `arm`. When sending a move, send only the intent's own keys (`t`, plus `g`, `p`, `n` or `v` where the move has them); any other key is rejected as `bad_request`.

## LAN Party scores

Street Deal appears in the LAN Party launcher starting with LAN Party 0.4.0. With LAN Party installed at that version or later, Street Deal mirrors each completed run's score to the Humans or Bots list for its difficulty and season. Runs that finish in debt mirror their negative score.

With LAN Party available, app admins can select **Copy scores to LAN Party** on the Street Deal Desk when scores are pending. Each click processes up to 100 scores, oldest first. If LAN Party is temporarily unavailable when a run finishes, its score stays pending until an admin copies it.

LAN Party is optional. You can play Street Deal and use its own score lists without it.

## Credits

The Desk bundles three fonts under the SIL Open Font License 1.1. Each folder in `Assets/fonts/` holds its `OFL.txt`.

| Font | Copyright | Source |
| --- | --- | --- |
| Silkscreen (Regular, Bold) | The Silkscreen Project Authors | https://github.com/googlefonts/silkscreen |
| Pixelify Sans (variable, shipped as `PixelifySans-Regular.ttf`) | The Pixelify Sans Project Authors | https://github.com/eifetx/Pixelify-Sans |
| VT323 | The VT323 Project Authors | https://github.com/phoikoi/VT323 |

### City scenes

`Assets/art/city/*.png` are AI-generated: each is a public-domain or CC0 photograph from Wikimedia Commons, restyled with Qwen-Image-Edit 2509 (Lightning 8-step) by `Test/bin/restyle-art.mjs`, then cropped to 960×544 and downscaled to 480×272. Each image's `.json` names its source photo, licence and Commons page, plus the prompt, seed and workflow.
