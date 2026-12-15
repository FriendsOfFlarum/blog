# Permissions & the review workflow

FoF Blog adds its own permission category (**Blog**) under
*Administration → Permissions*. By default, all three permissions are granted to
**Moderators**.

## Permissions

| Permission | Key | Allows |
| --- | --- | --- |
| **Write articles** | `blog.writeArticles` | Create blog articles (create a discussion in a blog tag, or move one into a blog tag). Without it, both are denied. Also allows editing the summary, featured image and display options of your own articles, and of other articles whose discussion you can rename or whose posts you can edit. |
| **Auto-approve posts** | `blog.autoApprovePosts` | Bypass the review queue — articles by these users are published immediately even when review is required. |
| **Approve posts** | `blog.canApprovePosts` | Approve articles that are pending review, and see pending articles. Does **not** require **write articles** — a reviewer-only group can publish pending articles but cannot edit their content. |

These are surfaced to the frontend as the `canWriteBlogPosts` and
`canApproveBlogPosts` forum attributes.

Under the hood, authorization is expressed as abilities on the `BlogMeta` model
(`FoF\Blog\Access\BlogMetaPolicy`): `update` (anyone who can `edit` or `approve`), `edit` (changing an article's meta content is for writers who authored the
discussion, or can rename it or edit its posts) and
`approve` (publishing a pending article is approver-only).

## The review workflow

When **Require review** is enabled in the blog settings, a new article is created
in a *pending review* state and is hidden from the public overview until
approved — **unless** its author has **auto-approve posts**, in which case it is
published straight away.

The flow:

1. A user with **write articles** publishes an article.
2. If review is required and the author lacks **auto-approve posts**, the
   article's `is_pending_review` flag is set.
3. A user with **approve posts** approves it (clearing the flag), and it goes
   live.

If **Require review** is off, articles are published immediately on creation
(subject only to **write articles**).

The same applies when an existing discussion is moved into a blog tag: if review
is required and the user moving it lacks **auto-approve posts**, the discussion,
replies included, is hidden until it is approved, even from that user unless they
started it or can approve posts. Moving an article from one blog tag to another
doesn't need a new review.

## How it's enforced

This is gated server-side: when a discussion is created in or moved into a blog
tag, the extension checks `blog.writeArticles` and throws a permission error if
the actor lacks it. The pending-review flag is then computed from the
**Require review** setting and that user's **auto-approve posts** permission.

While an article is pending, its discussion is marked private, so it is left out
of tag and author discussion counts and of each tag's latest activity. Only its
author and users with **approve posts** can see it. Approving it makes it public
and updates those counts, unless another extension (such as Approval) keeps the
discussion private too.

Disabling FoF Blog doesn't publish pending articles: they stay private, out of
reach until it is enabled again. (If Approval is also holding one, approving its
post in the meantime does publish it.) Uninstalling FoF Blog (purging its data)
turns them into hidden discussions, which moderators can restore or delete.
