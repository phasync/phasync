# Contributing

## Quick Guide

1. [Fork](https://help.github.com/articles/fork-a-repo/) this repository to your own GitHub account and then [clone](https://help.github.com/articles/cloning-a-repository/) it to your local machine.
2. Install the dependencies (`composer install --dev`)
3. Create a new branch (`git checkout -b feat/new-feature`)
4. Write your feature or fix and make sure tests pass and code standards are met (see below)
5. Commit your changes (`git commit -m 'feat(new-feature): some feature or fix'`)
6. Push to the branch (`git push origin feat/new-feature`)
7. Open a pull request

## Working with Docker 🐳

This project provides a Docker setup that allows working on it using any of the supported PHP versions.

To use it, you first need to install:

* [Docker](https://docs.docker.com/get-docker/)
* [Docker Compose](https://docs.docker.com/compose/install/)

Make sure the versions installed support [Compose file format 3.9](https://docs.docker.com/compose/compose-file/).

You can then build the images:

```console
docker-compose up --build -d
```

Now you can run commands needed to work on the project. Services are named `phasync-82`
through `phasync-85`, matching the PHP versions phasync supports. For example, say you want to
install the dependencies on PHP 8.2:

```console
docker-compose run phasync-82 composer install
```

or to enter the container for PHP 8.4:

```console
docker-compose exec phasync-84 sh
```

## Testing

To run the test use the command below:

```bash
composer test-all

# or if you want test until first defect

composer test
```

### Programs in the documentation

`tests/DocsTest.php` runs every ```` ```php ```` block in `README.md` and `docs/*.md` that starts
with `<?php`: it must end with exit status 0 within 10 seconds, and print what its
`// Outputs: text` comments say. A block without `<?php` is a fragment and is not run. A comment
on the line just above a block changes how it runs:

- `<!-- not run: the reason -->`: it is not run.
- `<!-- serves 8080 -->`: a server; it must answer `GET /` on a free port put in place of 8080.
- `<!-- local http -->`: its `http://` and `https://` URLs go to a local server, so no test needs
  the network.
- `<!-- runs until stopped -->`: it must still run after 2 seconds, with nothing on stderr.

A fenced block below an `<!-- output -->` comment, after a program, is what the program prints.

## ChatGPT assistance!

By pasting the [`CHATBOT.txt`](./CHATBOT.txt) file into ChatGPT or your preferred chatbot, you can get assistance and ask questions about how to integrate `phasync` with your projects.

## Contributors

Below the list of all contributors:

* [`Contributors`](https://github.com/phasync/phasync/graphs/contributors)
