# Recipe Tree

Turns a photo of a cookbook page into a "Cooking for Engineers" style table.

- `index.html`: the whole app. No build step.
- `scan.php`: sends the photos to Claude and returns the recipe as JSON. It keeps the API key off your phone.

It runs on any web host with PHP 8 and curl. These steps are for DreamHost and need only a web browser.

## Set it up on DreamHost

You need an API key from the [Claude Console](https://platform.claude.com/settings/keys), and a domain or subdomain hosted at DreamHost.

When you finish, the files are here (`example.com` stands for your domain):

```
your home folder/
├── recipe-tree-config.php    your API key and app token, not on the web
└── example.com/              your site's folder
    ├── index.html
    └── scan.php
```

1. **Download the files.** Get [the zip](https://github.com/winterbeef/recipe-tree/archive/refs/heads/main.zip), right-click it in Windows and choose Extract All. You need only `index.html` and `scan.php`.

2. **Turn on HTTPS.** In the [DreamHost panel](https://panel.dreamhost.com), open Manage Websites and click Manage for your site. On the Security tab, add the free Let's Encrypt certificate if it isn't there. This takes 5 to 10 minutes.

3. **Check PHP.** On the Settings tab, click Manage next to PHP. Use version 8.2 or later.

4. **Upload the app.** On the Content tab, click File Manager. Open the folder named after your domain and upload `index.html` and `scan.php` into it. If a site is already there, make a new folder inside it, such as `recipes`, and upload them there.

5. **Create the config file.** Go up to your home folder, the one that contains your domain's folder. Create a new file there named `recipe-tree-config.php` with this in it:

   ```php
   <?php
   return [
       'anthropic_api_key' => 'paste your API key here',
       'app_token' => 'make up a long random password here',
   ];
   ```

   Never put this file in your site's folder or in this repository. If the File Manager won't let you go up, connect with SFTP instead (WinSCP is free). The login is on the Content tab under Show Login Info.

6. **Connect the app.** On your phone, open `https://example.com/`, or `https://example.com/recipes/` if you made that folder. Open Settings at the bottom and enter the same app token. Then scan a page.

## If a scan fails

The app shows the reason. For more detail, look at the site's PHP error log. A scan stops after 110 seconds, because DreamHost can stop PHP at 120.
