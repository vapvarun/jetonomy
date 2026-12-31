---
title: "Connect Members"
category: "mobile-app"
order: 2
---

# Connect Members

There is **no separate "connect your site" step**. Everyone - you and your members - signs in to the app the same way, and WordPress decides who can do what. This page explains the sign-in flow and how roles work.

## What You Will Learn

- How the site address is provided (typed vs baked in)
- How members create a secure Application Password
- How admin and member roles are handled automatically

## The site address

- **Shared Jetonomy app:** each person types your community's web address (for example, `https://yourcommunity.com`) once.
- **Your own branded app:** the address is baked in, so members never type it - they just open your app and sign in.

## How everyone signs in - Application Passwords

The app authenticates with **WordPress Application Passwords**, a secure feature built into WordPress core. It is *not* the member's normal password, and it can be revoked at any time without changing their real password.

Each person creates their own:

1. Log in to your site's wp-admin
2. Go to **Users -> Profile** and scroll to **Application Passwords**
3. Enter a name like `My Phone` and click **Add New Application Password**
4. WordPress shows a code like `abcd efgh ijkl mnop` - copy it
5. In the app, enter the **site address** (if asked), the **username**, and paste that **code**

> Application Passwords require your site to be served over HTTPS in production. Some security plugins disable them - if sign-in fails, confirm Application Passwords are enabled.

## Minimum age: 16

The app is for people aged 16 or older. The first time it opens, it asks the phone for an age range, or asks for a month and year of birth. Anyone younger cannot use the app. The rule is the same for every site, and there is no setting for it. The app does not send the date of birth to your site.

Your website has no such limit, so younger members can keep using it in a browser.

## If members can sign in but cannot post

Some hosts run PHP as CGI or FastCGI and drop the `Authorization` header before WordPress sees it. The app then signs in but every post, reply or vote fails with "Sorry, you are not allowed to do that" or a 401. Ask your host to pass the header through, or add one line yourself:

- **Apache (`.htaccess`)** - WordPress adds this line itself since version 5.6. If your `.htaccess` was written before then or by hand, add it inside the `# BEGIN WordPress` block, after `RewriteEngine On`:
  ```apache
  RewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]
  ```
- **Nginx with PHP-FPM** - add this to the `location ~ \.php$` block, then reload Nginx:
  ```nginx
  fastcgi_param HTTP_AUTHORIZATION $http_authorization;
  ```

Jetonomy reads the header under both names hosts use (`HTTP_AUTHORIZATION` and `REDIRECT_HTTP_AUTHORIZATION`), so no plugin setting is needed once the host passes it.

## Admins vs members - automatic

The app reads each person's role from WordPress, so there is nothing extra to set up:

- **Admins and moderators** also get a **Manage** area in the app (moderation queue, flags, announcements, analytics).
- **Members** see the community (feed, topics, spaces, messages).

Being an admin in WordPress *is* the connection - no extra "register the app" action is needed.

![A member's profile in the mobile app, showing their reputation, badges, and posts](../images/mobile-app/05-profile.webp)

## Revoking access

Anyone can revoke a device from the same **Users -> Profile -> Application Passwords** screen, or sign out / remove the community inside the app. Revoking does not affect their account or their real password.

## Next steps

- [Get the App](03-get-the-app.md) - how to get a branded app of your own
- [Brand Your App](01-brand-your-app.md) - set your logo, color, and name
