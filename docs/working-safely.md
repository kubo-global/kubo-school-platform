# Working safely on a school's server

With `kubo` you can change a whole school in one command. This page is for everyone who uses it: what `kubo` does to prevent mistakes, what you do yourself, and how to go back. The commands themselves are in [the kubo README](../tools/kubo/README.md).

## What kubo does

| | Asks | Makes a backup first |
|---|---|---|
| **Looking**: `status`, `readiness`, `usage`, `settings`, `backups` | nothing | no, nothing changes |
| **A small change**: `set`, `photo`, `logo`, `pupil`, `teachers`, `staff`, `curriculum`, `mapping` | `y` | no |
| **A big change**: `deploy`, `structure`, `rollover`, `import` | the school's name | yes |
| **A new school**: `setup` | the school's name | no, there is no data yet |

- Each of these changes shows a preview first. Only what the preview showed is carried out.
- A big change asks for the school's name, so that you look once more at which school it is.
- If the backup fails, nothing is changed.
- If someone saved marks or a register in the last 30 minutes, `kubo` says so before a big change. It does not stop you.

`backup` and `support` work differently: a backup only adds a copy, and `support` asks for `y` and gives a sign-in link.

`roles` asks for `y` and also needs `--approval`. `kubo ssh` gives you a shell on the server: there, nothing on this page protects you.

## What your computer may do

On a new computer, `kubo` only looks. You allow more per school:

```
kubo may                     what it may do now, for each school
kubo may <school> small      small changes, open and confirm
kubo may <school> all        also big changes, roles and kubo ssh
kubo may <school> look       back to looking only
```

You can always see the preview of a change, also when you may only look. So you can prepare it and let someone else carry it out.

This prevents mistakes. It is not a lock: someone who can reach the server can still get around it.

## What you do

1. Look first: `kubo status <school>`.
2. Do big changes after school, and tell the school before you start.
3. Read the whole preview. Are the numbers what you expect? If not, press enter to stop.
4. Afterwards, run `kubo status <school>` again and open KUBO in the browser.

## The way back

For a small change, make the opposite change: set the old value again, or use `kubo pupil <school> <id> back` for a pupil marked as left.

For a big change, the backup is the way back. **It replaces everything in KUBO with the data from the moment of the backup. Marks saved after it are gone.** So stop first, and ask someone who has done it before.

`kubo` printed where the backup is when it made it; `kubo backups <school>` lists them. On the server (`kubo ssh <school>`), in KUBO's folder:

```
php artisan kubo:restore ~/kubo-backups/<file> --dry-run
php artisan kubo:restore ~/kubo-backups/<file>
```

The first line shows what would happen. The second asks, saves the data as it is now, and then restores. After a `deploy` this brings back the data, not the older version of KUBO.
