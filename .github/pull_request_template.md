<!-- Mail by Schönfelder EDV · Entwicklung: Schönfelder EDV, Marcel Schönfelder, Dresden, schoenfelder-edv.de -->

## What changes and why

## How it was checked

- [ ] `find . -name '*.php' -print0 | xargs -0 -n1 php -l` passes
- [ ] `bash bin/build.sh` passes
- [ ] New texts use the text domain `s-edv-mail`
- [ ] No passwords, keys or private addresses in code, tests or screenshots
