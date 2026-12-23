<div align="center">
  <img src="public/images/readme/pomodoro-technique.webp" alt="Pomopensource logo" width="80">
  <h1>Pomopensource</h1>
  <p>A cute, minimalist pomodoro app that shows you how much you worked.</p>
  <p><a href="https://pomopensource.corentindupaigne.com"><strong>Try it online »</strong></a></p>
</div>

| | |
|---|---|
| ![Timer](public/images/readme/home.webp) | ![Today's stats](public/images/readme/stats.webp) |
| ![Stats calendar](public/images/readme/calendar.webp) | ![Settings](public/images/readme/settings.webp) |

## Features

- **Timer:** your own durations, backgrounds and alert sounds
- **Subjects:** note what you are working on
- **Stats:** see your focus time by day, week and month
- **[Discord Activity](https://discord.com/discovery/applications/1557798944061399090):** share one timer with everyone in a voice channel

## Install

With [Docker](https://docs.docker.com/get-docker/):

```bash
git clone https://github.com/corentin-dupaigne/pomopensource
cd pomopensource
docker build -t pomopensource .
docker run -p 8080:80 pomopensource
```

Then open http://localhost:8080.

## License

[MIT](LICENSE). Alert sounds from [BigSoundBank](https://bigsoundbank.com) (CC0).
