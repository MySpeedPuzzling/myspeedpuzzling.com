# Home collection - status

Living record (newest first). Design: `README.md`, plan: `implementation-plan.md`.

## 2026-12-06

- Jan's answers on the brainstorm: D2 free up to 6 photos, D3 private + ask when listing, D4 Claude decides (copies
  number), D5 keep in history, D6 sharing with chosen people now. D1 explained, default taken (rule stays + "Your
  copy"). Orchestrated build started on branch `home-collection` (worktree `.claude/worktrees/home-collection`).
- Copies are public like the comment ("2 copies" badge when > 1). Sharing with chosen people is free.

## Launch list (Jan / ops)

- [ ] lily.srv images nginx: deny `private/` (like `online/`) - before the photos are switched on in production
- [ ] lily.srv cron: `myspeedpuzzling:prune-copy-photos` daily
- [ ] The migration runs on deploy (web container boot)
