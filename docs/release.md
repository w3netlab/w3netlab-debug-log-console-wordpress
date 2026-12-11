# How to publish a release

Step 7 publishes to real sites. Nothing before it does.

The commands are for PowerShell 7. They use version `1.1.0`. For another release, replace it with
the number after `Stable tag:` in `readme.txt`.

1. Merge the pull request on GitHub, then get the merged code:

   ```powershell
   Set-Location "$HOME\source\repos\w3netlab-debug-log-console-wordpress"
   ```

   ```powershell
   git switch main && git pull
   ```

2. Build the release files. They go to `dist\w3netlab-debug-log-console`:

   ```powershell
   npm run build
   ```

3. Get the WordPress.org copy. It goes to a new folder next to this one:

   ```powershell
   svn checkout https://plugins.svn.wordpress.org/w3netlab-debug-log-console "$HOME\source\repos\svn-w3netlab-debug-log-console"
   ```

   If the folder already exists from an earlier release, use this instead:

   ```powershell
   svn update "$HOME\source\repos\svn-w3netlab-debug-log-console"
   ```

4. Copy the release files into `trunk`:

   ```powershell
   Copy-Item -Path "dist\w3netlab-debug-log-console\*" -Destination "$HOME\source\repos\svn-w3netlab-debug-log-console\trunk" -Recurse -Force
   ```

5. Go to the WordPress.org copy, add any new files, and create the version folder:

   ```powershell
   Set-Location "$HOME\source\repos\svn-w3netlab-debug-log-console"
   ```

   ```powershell
   svn add --force trunk
   ```

   ```powershell
   svn copy trunk tags/1.1.0
   ```

6. Look at what will be published. `M` means changed and `A` means added:

   ```powershell
   svn status
   ```

   ```powershell
   svn diff trunk
   ```

   If a file was removed from the plugin, also run `svn delete` for it in `trunk` before step 5.

7. **Publish:**

   ```powershell
   svn commit -m "Release version 1.1.0" --username w3netlab
   ```

   `w3netlab` is your WordPress.org username. The password is your **SVN password**, not your
   normal login password. You set it at WordPress.org: your profile, then Account & Security,
   then SVN credentials.

8. Mark the version on GitHub:

   ```powershell
   Set-Location "$HOME\source\repos\w3netlab-debug-log-console-wordpress"
   ```

   ```powershell
   git tag -a 1.1.0 -m "Version 1.1.0" && git push origin 1.1.0
   ```

After some minutes, check https://wordpress.org/plugins/w3netlab-debug-log-console/ and update the
plugin on one test site first.

## New screenshots, banner or icon

These live in `.wordpress-org` here and in `assets` in the WordPress.org copy. Copy them there
before step 6:

```powershell
Copy-Item -Path "$HOME\source\repos\w3netlab-debug-log-console-wordpress\.wordpress-org\*" -Destination "$HOME\source\repos\svn-w3netlab-debug-log-console\assets" -Force
```
