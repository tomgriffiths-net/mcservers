# mcservers
This is a package for PHP-CLI that is able to manage local minecraft servers on Windows and Linux (tested on Ubuntu).
<br>

Each server runs with the Java it needs, installed through the e_java package when the server is created or updated. Most types run on exactly the Java their Minecraft version is made for
(the server's exactJavaVersion, e.g. Java 21 for 1.21.1 even when Java 25 is installed), types that only say a minimum (Velocity and Waterfall) use the oldest installed Java that is at least the server's minJavaVersion.
Servers made by older versions of mcservers have their Java worked out once when PHP-CLI next starts. Backups need 7zip, which the e_7zip package installs. Backups made by older versions are RAR archives, restoring one needs RAR or an unrar (the e_rar package can install either, on Fedora it asks which), or a 7zip that can open .rar files (Windows' 7-Zip can).

# Server types
The types are vanilla, paper, purpur, forge, neoforge, velocity and waterfall, see typeInfo.json.
- **Forge** and **NeoForge** are set up by their installer, through the forge_installer and neoforge_installer packages, which read the versions there are from Forge's and NeoForge's Maven repositories (again after an hour, and saved for when they can't be reached). Only Minecraft 1.17 and newer are offered for Forge, NeoForge goes back to 1.20.1. A NeoForge server's special version is its NeoForge version, e.g. 21.1.77 for Minecraft 1.21.1, 26.1.2.130 for 26.1.2, and 47.1.106 for 1.20.1 (installed like Forge). The installer's output is saved to installer.log in the server's folder.
- Forge's recommended build for a Minecraft version (from its promotions_slim.json, the recommended label on Forge's website) is the default, and labelled "(recommended)" on the website. Not every version has one, those default to the newest build.
- NeoForge has two channels: stable (only the NeoForge versions that aren't betas, and only the Minecraft versions that have one) and beta (every version, including those ending in -beta).
- Velocity has a recommended channel, the default: its releases. Snapshots only have builds in the less stable channels, and versions without builds in the chosen channel aren't listed.
- If making a server fails part way, such as its installer failing, its folder is deleted so its id can be used again.

## Making servers in the background
**createServerOn()**, which the website uses, makes Forge and NeoForge servers in the background, like updates (see below): it picks an id, starts a separate PHP-CLI process (createWorker) on the server's PC that runs createServer() with that id, and returns the id straight away. Meanwhile getManagerStates lists the server with the state "installing" (so its id isn't given out again), and the **creationStatus** action (id) says how it is going: ['status' => creating, done, failed or unknown, 'error', 'type', 'version', 'specialVersion', 'name', 'startedAt', 'finishedAt']. What is being made, and how it went, is in [servers folder]/creating/[id].json for a day, with the process's output in [id].log next to it, and the installer's output in [id]-installer.log if making the server failed (its folder is deleted). Other types are made straight away as before.

# Deleting servers
**deleteServer(id)** moves the server's folder to [servers folder]/deleted/[id]-[time], and leaves its backups where they are. Its id is then retired: it isn't given to a new server, which would otherwise take on the old server's backups (and its automatic backups could delete them). The main PC keeps the list for every PC, servers deleted before mcservers 1.39.0 are added from the deleted folder.
- **listRetiredServers()**: the retired ids, with how many backups each still has: a list of ['id', 'name', 'type', 'version', 'node', 'deletedAt', 'backups', 'backupBytes', 'error'].
- **deleteRetiredBackups(id)**: deletes every backup a deleted server still has, on the PC it was on.
- **freeRetiredId(id)**: lets the id be given to a new server again. Refused while it still has backups.

On Windows a folder can't be moved while a program has a file in it open, so moving it is tried for 10 seconds. **deleteServerResult(id)** (the deleteServerResult action) deletes without asking and says why it couldn't: ['success', 'error'].

Deleting a server also clears what the server manager remembered about it (its console, its last backup and update results) and its files in the updating and creating folders. The website lists deleted servers under the servers list.

# Updating servers
**updateServer(id, version, keepArgs)** updates a stopped server to another version (version is an array with version and specialVersion, or the latest if left out). Types with a jar (vanilla, Paper, Purpur, Velocity, Waterfall) have the new jar copied in. Types made with an installer (Forge, NeoForge) have the new version's installer run in the server's folder, which adds the new version's libraries next to the old ones and leaves the worlds, mods and configs alone:
- Only once the installer has worked, and the file the server starts from is there (setup.installedFile), is the server changed to the new version. If anything fails, the server stays on its old version and still starts.
- The old version's own files are then deleted (setup.versionFiles), such as its libraries folder and, for Forge 1.20.3 and newer, its shim jar. A version that starts differently from the old one has its jarFile and customArgs changed to suit, e.g. Forge 1.20.4 starts from a shim jar where 1.20.1 starts from an arguments file.
- Mods aren't updated. A new Minecraft version usually needs new versions of them.

The manager's **queueUpdate** action (the website's Update page uses it) does this in the background: a running server is stopped (players are warned for 10 seconds) and started again afterwards, and it can be backed up first as a backup by hand. Jar types are then updated straight away. Installer types are updated by a separate PHP-CLI process (updateWorker), as installers take minutes, so the server manager carries on meanwhile and the server's state is "updating". What that process is installing, and how it went, is in [servers folder]/updating/[id].json, with its output in [id].log next to it. While it runs the server can't be started, backed up, restored, moved or deleted, even if the server manager is restarted meanwhile (for up to an hour).

# Players online
The players manager action (see manage) asks a running server who is online with its own console command, and reads the answer from its log, so it needs no RCON client:
"list uuids" on Minecraft servers (any type; old ones that put the names on a second line, and Bukkit's list, are read too), and "glist all" on Velocity and Waterfall,
which gives each player's server. The answer is kept out of the console, and only asked for when something wants it (the website's Players page, every 5 seconds while it is open).
An answer from the last 2 seconds is used again, and the action waits up to 2 seconds for a new one.
- **players**: returns ['success', 'error', 'state', 'proxy', 'canKick', 'canSend', 'online', 'max' (null for proxies), 'players' => a list of ['name', 'uuid' (null if the server doesn't give it), 'server' (proxies), 'whitelisted' (null if the server has no whitelist mcservers manages), 'whitelistUuid' (the UUID it is on the whitelist with, matched by name if the server sees an offline UUID)], 'servers' (proxies: the servers players can be sent to), 'whitelist' => ['kind', 'enabled'] or null, 'time'].
- **kickPlayer** (extra ['name', 'reason']): kicks a player off a Minecraft server. Proxies have no kick command.
- **sendPlayer** (extra ['name', 'server']): sends a proxy's player to another of its servers ("send").
- Removing a player from the whitelist is whitelistSet with ['remove' => [their whitelistUuid]].

# Mods, plugins and datapacks
Content added from Modrinth (**addModrinthContentToServer**) has a json file next to it saying which Modrinth project and version it is (projectId, versionId, and linkedBy: add, file or search).
- **contentUpdates(id, type)**: for mods, plugins or datapacks, finds which have newer versions on Modrinth for the server's loader and Minecraft version. Files added by hand that are on Modrinth are recognised by their SHA-1 and get a json file (linkedBy file). A newer version is one at least as stable: a release is only updated to a release, a beta to a release or beta. A newer version that is less stable is given as 'newer' (e.g. a project that only puts out alphas after a beta). Returns ['success', 'error', 'files' => file name => ['projectId', 'title', 'linkedBy', 'installed', 'latest', 'update', 'newer']].
- **updateContent(id, type, fileNames, newer = false)**: replaces files with their newest versions, adding anything they now need that isn't there (projects that are there are left as they are). With newer, they are updated to the 'newer' version instead, and from then on to versions as unstable as that. The server has to be stopped. Returns ['success', 'error', 'results' => file name => ['success', 'error', 'file', 'added']].
- **deleteContent(id, type, fileName)**: deletes a mod, plugin or datapack and the json file next to it (a datapack folder with everything in it). The server has to be stopped. Returns ['success', 'error'].
- **linkContent(id, type, fileName, projectId)**: links a file added by hand to a Modrinth project (linkedBy search), working out its version from its file name if the project has a file of that name. **unlinkContent(id, type, fileName)** undoes it.
Paper and Purpur also use plugins made for Spigot and Bukkit, and Waterfall those for BungeeCord. Velocity and Waterfall plugins are looked for on Modrinth by loader only, as a proxy's version is its own and Modrinth lists the Minecraft versions players can join with (contentGameVersion()).
listContents() doesn't list folders, such as a plugin's config folder, apart from datapacks that are folders (with a pack.mcmeta).

# Backups
Backups are 7z archives of the whole server folder (7zip's fast level 3, a world's region files are already compressed), saved in the backups folder as [server id]/[backup name].7z, the server's mcserversInfo.json is inside the archive. Backups made by older versions are [backup name].rar: they are listed, restored, deleted and kept or cleaned up the same way, restoring one needs something that can open .rar files (see above). The backupFormat setting ("7z" by default) can be "rar" to keep making RAR backups, which needs RAR that can create archives (e_rar::canCreate(), on Fedora the full rar), otherwise 7z backups are made.
A running server is stopped for a backup (so the backup is complete), and started again afterwards. Backups are done one at a time.

Every server is backed up automatically each day at 04:00 by default, set by autoBackup in its mcserversInfo.json (see Server Data), or with **setAutoBackupSettings(id, changes)** (the website's Backups page uses it). The days of the week can be limited with days, e.g. ["sat", "sun"]. Players are warned 5 minutes before the server stops.
Changing the time or days never starts a backup straight away, even if the new time has already passed today: the first is at the next new backup time.
**backupOverview(id)** gives a server's settings, when its next automatic backup is, and its backups, saying which automatic ones the keep settings will delete. **listBackups(id)** lists a server's backups.
A server that hasn't been started since its last backup is skipped. Automatic backups are named auto-[date]_[time], e.g. auto-2026-12-11_04-00-00, and only these are ever deleted:
after each automatic backup, the newest one of each of the last 3 days is kept, plus the newest of the week before those, so there are 4, the oldest being 3 to 9 days old.
A backup time missed while the server manager wasn't running is caught up once when it next runs. The manager keeps track of this in backupState.json in each server's backups folder ([server id]/backupState.json), with lastSlot, usedSinceBackup and latest (the newest backup's name). As a server is only on one PC, PCs sharing a backups folder (such as a network share) never write the same file. The file is only written when something in it changes (a backup time passing, the server starting, a backup finishing), and the check for due backups every 30 seconds doesn't open it, it looks at its size and modified time and only reads it again if it has changed, so a backups folder in OneDrive isn't touched every 30 seconds. Older versions kept every server's in autoBackups.json and latestBackups.json, which is carried over the first time.

Backups made by hand are named manual-[date]_[time] unless a name is given, players get a 10 second warning before a running server stops.

A backup on the PC the server is on can be restored with the manager's **queueRestore** action (the website's Backups page uses it): a running server is stopped (players are warned for 10 seconds) and started again afterwards. It can first be backed up as it is now, as a backup by hand. The backup is extracted in the background to the restoring folder inside the servers folder, and only once that has worked is it swapped in for the server's files, which are then deleted. If anything fails the server's files aren't changed. The backup is kept unless asked otherwise. Restoring needs RAR.

**deleteBackup(id, name)** deletes a backup, unless it is being restored.

On Windows, when the backups folder is inside a OneDrive folder (one named by the OneDrive, OneDriveConsumer or OneDriveCommercial environment variables, or a folder named OneDrive or "OneDrive - [organisation]"), backups can be kept online-only to save space on the PC:
- **setBackupStorage(id, name, where)** makes a backup online-only ("online", `attrib +U -P`, OneDrive frees its space once it has uploaded it) or always kept on the PC ("local", `attrib -U +P`, downloading it if it is online-only). **backupStorage(id)** says where each backup is: local, online or pinned (always on the PC), read with one attrib command. backupOverview() gives it as each backup's **storage**, with **oneDrive** (the OneDrive folder, or null).
- PCs can share one backups folder, such as nodes reaching the main PC's OneDrive folder through a network share. The PC with the OneDrive folder does the OneDrive things (attrib) for every server's backups in it, wherever the server is: a mcservers-backups.json marker in the backups folder says which PC that is (the main PC claims its own), and a node whose backups folder is the main PC's (the same marker) leaves it to the main PC. Network paths (\\\\server\\share) are never treated as OneDrive. The main PC fills in each backup's storage for the website and makes the node's servers' backups online-only, getting their settings with **onlineOnlyInfo()**.
- With **onlineOnly** on in a server's autoBackup settings, every backup but the newest is made online-only once it is **onlineOnlyAfterHours** old (12 by default, giving OneDrive time to upload it), checked every 10 minutes. Backups kept on the PC by hand are left alone. An online-only backup can still be restored, OneDrive downloads it when it is read.
<br>

For function documentation see https://www.tomgriffiths.net/php-cli/docs/packages/mcservers.html.

---
<br>

# Proxies
A Velocity server can be the single address players connect to, sending each player to a server depending on the address they used (Velocity's forced hosts), e.g. mc044.example.com to server 044.
- **proxyRoutes(proxyId)** reads the routes from velocity.toml, **setProxyRoutes(proxyId, routes, default, keep)** sets them, only changing its [servers] and [forced-hosts] sections. Each route has a hostname and a list of servers, which Velocity tries in order: a player goes to the next one if a server isn't running or turns them away, such as with its whitelist (['hostname', 'server', 'backup'] is also accepted). The default servers (Velocity's try list) are where players with any other address go, also tried in order, and where players kicked from a server are moved to. With none, those players are turned away. Servers a route uses are given server-ip=127.0.0.1 so players can only reach them through the proxy, as they run with online-mode off.
- **proxyChecks(proxyId)** checks the proxy and its servers work together: modern forwarding, the forwarding secret, online-mode, server-ip, ports, Proxy Compatible Forge (NeoForge, and Forge 1.13 and newer) or Paper's Velocity settings, and that vanilla servers aren't behind it. **proxyFix(proxyId, fix, serverId)** fixes what a check found, including installing Proxy Compatible Forge from Modrinth.
- proxyChecks also points out a route where every server has its whitelist on, as players on none of them are turned away rather than sent to an open server.
- A running proxy picks up changed routes with `velocity reload`, which the manager's proxySaveRoutes action sends. The proxy's port is read from bind in velocity.toml, so it can be any free port, such as 25565.
- With nodes (see Nodes), a proxy can send players to servers on any PC. The main PC gives the proxy's PC the address of each server on another PC (the node's address, or this PC's own address on the network the proxy's PC is on), and does the parts for those servers on their own PC: **proxyServerChecks(id, context)** checks a server against the proxy, **proxyServerFix(id, fix, secret, serverIp)** fixes it (such as giving it the proxy's forwarding secret), and the manager's proxySetServerIp action sets its server-ip.
- A server only a proxy on its own PC uses gets server-ip=127.0.0.1. One a proxy on another PC uses gets a blank server-ip, so it can be reached over the network. Players who connect to it directly are turned away, as they don't have the forwarding secret, so only its own PC's firewall and router need to keep its port from the internet (don't forward it). The checks also test the proxy's PC can connect to each running server on another PC, which a firewall can stop.

# Settings
The website's Settings page shows a server's main settings, described in files/specialSettingsInfo.json (the entries with a label): name, memory, port, message in the server list, world name, difficulty, game mode, hardcore, view and simulation distance, spawn protection, max players, PvP, flight and command blocks.
Each is kept in mcserversInfo.json (name, memory), in server.properties (its "property"), or in a special setting of the server type, such as velocity.toml's motd and show-max-players for Velocity (the port is the port part of bind). A server only shows the settings it has, so Velocity shows its name, memory, port, message and max players.
- **commonSettings(id)** gives the settings with their current values, see the function for the details.
- **setCommonSettings(id, changes)** checks and saves them (key => value), nothing is saved if one is wrong. A new port is checked against the other servers, and proxies that send players to the server are given its new port. Text is escaped for server.properties, so characters such as § and emoji keep working.
- The manager's **setSettings** action does the same, and tells a running proxy to reload when only its message or player count changed. It returns whether a restart is needed.

# Memory
- **systemMemory()** gives the computer's total and available memory in MB. Linux reads /proc/meminfo. Windows tries the ffi extension (fastest, extension=ffi in php.ini), the com_dotnet extension, PowerShell and then WMIC, and sticks with the first that works. PowerShell and WMIC take around a second, so their results are kept for 10 seconds. Why it can't be read is logged, and given as **problem** by memoryOverview().
- **memoryDiagnostics()** tries every way of reading the memory and says how each went, for finding out why it can't be read: run `mcservers::memoryDiagnostics()` in PHP-CLI.
- **memoryOverview()** gives the total, available, the memory used by running servers (also per server) and by everything else, for the website's servers list. It must run in the communicator server, where the server manager is.

# Whitelists
Servers behind a proxy run with online-mode off, so their own `/whitelist add` uses a made-up offline UUID for a player who hasn't joined them yet, and that player is then turned away. mcservers adds players with their real UUID instead.
- **lookupPlayer(nameOrUuid)** finds a player's account with Mojang's API, or in a server's usercache.json if Mojang can't be reached. Returns ['success', 'error', 'uuid', 'name', 'source'].
- **whitelistInfo(id)** reads a server's whitelist: ['kind', 'enabled', 'enforced', 'players' => [['uuid', 'name']]]. kind is "server" (whitelist.json and server.properties) or "globalwhitelist", a Velocity proxy with the Global Whitelist plugin (plugins/global-whitelist). **whitelists()** gives every server that has one.
- **editWhitelist(id, add, remove)** and **setWhitelistEnabled(id, enabled)** change the files. Turning a whitelist on also sets enforce-whitelist, so players taken off it are kicked.
- The manager's **whitelistSet** action does the same for a running server too, see Server manager.

# Nodes
Servers can run on more than one PC. The PC the website talks to is the main PC, and every other PC (a node) runs PHP-CLI with mcservers and its own communicator_server. Each node is fully in charge of its own servers: the main PC only keeps a map of which PC has which server id, and passes on anything the website asks about a server to the PC that has it. To the website every server looks like it is on the main PC.
- Nodes are kept in the setting `nodes` (name => address, port, password), and the map in `nodeServers` (id => node, name, type, version, memory, so a node's servers still show while it can't be reached).
- **saveNode(name, address, port, password)** adds or changes a node. It connects first, and refuses a node with a server id another PC already uses. Each node keeps its own communicator password, which is sent with each message to it, so the PCs don't need the same password. **removeNode(name)** forgets one (its servers stay on it). **listNodes()** gives every PC with whether it can be reached, its mcservers version and how many servers it has.
- The website uses the communicator actions, which go through **nodeCall(action, ...args)**: an action about one server goes to the PC that has it, the servers list, memory and whitelists are gathered from every PC (each server gets a 'node' key, "" for the main PC), and everything else runs on the main PC. A server on a PC that can't be reached has the state "unreachable", and a PC that couldn't be reached isn't tried again for 15 seconds so pages don't wait on it.
- **createServerOn(node, version, serverData)** makes a server on a PC ("" for the main PC) with the lowest id no PC uses, so ids stay unique across all of them. **serverNode(id)** says where a server is.
- **nodeFiles(node, op, path, contents)** lists, reads or writes a file on a PC, for the website's file viewer.
- The main PC waits while a node does a slow action, such as making or updating a server, the same as it does for its own servers.
- A proxy can send players to servers on any PC, see Proxies. Servers can be moved between PCs, see Moving servers.
- The communicator doesn't encrypt anything, passwords included, so keep the PCs on one network or connect them with a VPN.

# Moving servers
A stopped server can be moved to another PC with **moveServer(id, to)** (to is a node's name, "" for the main PC), which the main PC does, one server at a time. **moveStatus(id)** gives how it is going, see moveJobSummary().
- A background PHP-CLI process on the main PC (moveWorker) copies the server's files from the PC it is on to the new one, in pieces of up to 8 MB through the communicators (small files go many to a request). Each piece is a short request, so every PC keeps answering while a server moves, and no other ports are used. The main PC's own side is read or written by the process itself. Pieces are 1 MB when the other PC has mcservers before 1.37.0 or communicator before 1.10.1. Each piece is checked with its MD5 when it arrives, and every file's modified time is kept.
- While it moves, its PC won't start or back it up (it has a mcservers-moving.json lock file), and the main PC won't change it. Servers show the state "moving".
- Once every file has arrived it is moved out of the way on its old PC and put in place on the new one, then deleted from the old PC. Its backups stay on the old PC (in its backups folder), so there are always backups of it somewhere, and its new PC makes its new ones. Its automatic backup state (backupState.json) goes with it, so it isn't due a backup straight away, and so does whether it starts with PHP-CLI (mainServers).
- Proxies that send players to it, or all of its servers if it is a proxy, are given its new address, and its server-ip is set for where its proxies now are.
- If anything fails before it is in place on the new PC it is put back, and what was copied is deleted. If the moving process stops part way, the main PC's manager starts it again to put the server back (or to finish deleting it from its old PC). Partly copied servers that couldn't be deleted (such as when the new PC went offline) are deleted by that PC after 6 hours.
- The PC receiving a server needs communicator_server 1.19.2 or newer: older versions keep every piece in memory until PHP-CLI is restarted. communicator 1.10.1 or newer on the PCs makes it faster, and lets it use 8 MB pieces. Moves use the moving folder inside the servers folder.

# Commands
All commands start with "mcservers", some functionality is only available through function calls or the website package.

## Selectors
- **all**: Selects all servers.
- **main**: Selects the servers in the mainServers setting.
- **on**: Selects servers that are currently on.
- **off**: Selects servers that are currently off.
- **[server id]**: Selects a specific server id.

## Command info
- **server [selector] list (ping)**: This prints a table of server information to the console, the ping option can be specified to also include on/off information.
- **server [selector] start/stop**: Starts or stops the selected servers.
- **server [selector] backup ([backup name]) (yes)**: Creates a backup (7z, see backupFormat) of the selected servers, by default the backup name is manual-[date]_[time], otherwise the name can be specified with [backup name] but is optional, the "yes" option can also be specified to force overwrite a named backup. A running server gets a 10 second warning, is stopped for the backup and started again afterwards.
- **server [selector] sendcommand [command]**: Sends a specified command to the selected servers, the command does not need to be in quotes as it is anything following sendcommand.

- **create (options)**: Creates a server with the specified options, options are: chan= (update channel), type= (server type), ver= (minecraft version), sver= (special version e.g. a build number).

## Full command examples
- **mcservers server all start**: Starts all the minecraft servers.
- **mcservers server on stop**: Stops all running minecraft servers.
- **mcservers server 001 backup weekly yes**: Creates a backup for server 001 called "weekly" and overwrites the old "weekly" backup.
- **mcservers server main sendcommand say hi**: Tells all the main servers to run "/say hi" in their consoles.
- **mcservers create**: Creates a default server.
- **mcservers create chan=snapshot**: Creates a server with the latest vanilla snapshot.
- **mcservers create type=paper chan=alpha**: Creates a paper server with the latest version, allowing for alpha builds
- **mcservers create type=paper ver=1.21.11 sver=110**: Creates a paper server with the minecraft version 1.21.11 using build 110.

---
<br>

# String replacements
Some string values can have replacements in them, kind of like code in the string but not code. These are in the format &lt;thing&gt; such as &lt;version&gt; which will be replaced as the servers version,
this can be usefull for things like referencing a jar path with the servers version as the name. Some replacements can have arguments, like &lt;file:path/to/file&gt; where it will be replaced with the contents of the file.
The name of the replacement and its arguments are seperated with a colon (:), if there are many arguments there will also be a colon between them. The colon can be escaped with \: to write a colon as part of the value of an argument rather than seperating the arguments.
If a replacement doesnt exist or the number of expected arguments is wrong, it will be ignored and left as is.

| Name           | What is it?                                                                                                                                       | Arguments                            | Example usage                                                        | Example replacement                                  |
|----------------|---------------------------------------------------------------------------------------------------------------------------------------------------|--------------------------------------|----------------------------------------------------------------------|------------------------------------------------------|
| type           | The type of the minecraft server.                                                                                                                 | none                                 | &lt;type&gt;                                                         | paper                                                |
| version        | The version of the minecraft server.                                                                                                              | none                                 | &lt;version&gt;                                                      | 1.21.11                                              |
| specialversion | The special version of the minecraft server.                                                                                                      | none                                 | &lt;specialversion&gt;                                               | 110                                                  |
| channel        | The channel that is currently being used to get server update information.                                                                        | none                                 | &lt;channel&gt;                                                      | STABLE                                               |
| serverdir      | The directory of the minecraft server.                                                                                                            | none                                 | &lt;serverdir&gt;                                                    | C:\\MyServers\\001                                   |
| serverdiresc   | The directory of the minecraft server but backslashes and single quotes are escaped for use within single quoted code strings.                    | none                                 | &lt;serverdiresc&gt;                                                 | C:\\\\MyServers\\\\001                               |
| ifwindows      | The first argument on Windows and the second anywhere else.                                                                                       | Windows value, other value           | &lt;ifwindows:win:unix&gt;_args.txt                                 | unix_args.txt (on Linux)                             |
| file           | Reads a file relative to the servers directory, requires that the file exists to work.                                                            | file path                            | &lt;file:logs\latest.log&gt;                                         | [13:58:25] [ServerMain/INFO]: Loaded 1470 recipes... |
| yamlfile       | Reads a value from inside a yaml file relative to the servers directory, the value has to be of type bool, string, int or float (double) to work. | file path, settings style value name | &lt;yamlfile:config\paper-global.yml:chunk-system/worker-threads&gt; | -1                                                   |
| tomlfile       | Reads a value from inside a toml file relative to the servers directory, the value has to be of type bool, string, int or float (double) to work. | file path, settings style value name | &lt;tomlfile:velocity.toml:bind&gt;                                  | 0.0.0.0:25565                                        |

Note: Settings style value name is the name of the value where array keys are seperated by forward slashes, the same format that the settings package uses for setting names.
<br>

These can be used in most places that take a string.
- Server Data
    - setup/installerFunction
    - setup/jarPathFunction
    - run/customArgs
    - run/jarFile
- Getlatest Data
    - version
    - specialVersion
    - listVersions
    - listSpecialVersions
    - exactJavaVersion
    - minimumJavaVersion
    - customArgs

---
<br>

# Server Data
Server data is the information stored in the mcserversInfo.json file that is in the root of a specific servers folder, this information defines how the server behaves and what it can do.

- **configVersion**: An integer specifying the version of the server data format, do not change this.
- **name**: A string containing the servers name.
- **version**: An array containing the version information for the server, do not change this.
    - **type**: A string specifying the type of minecraft server.
    - **version**: A string specifying the minecraft version of the server.
    - **specialVersion**: A string or integer specifying the sub version, this is type specific and can be used for things like build number within the same minecraft version.
- **run**: An array containing information on how to run the server.
    - **maxMem**: An integer specifying the maximum memory in megabytes the server can use.
    - **minMem**: An integer specifying the minimum memory in megabytes the server has to use.
    - **hideGui**: A boolean specifying weather to pass the nogui option to the minecraft server.
    - **jarFile**: A string specifying the jar file to run to start the server, only change this if you know what you are doing.
    - **customArgsOverwriteRun**: A boolean specifying weather the customArgs overwrite the regular run command, if true the customArgs is run as a command rather than passed as jvm arguments.
    - **customArgs**: A string specifying custom jvm arguments or a custom command, see customArgsOverwriteRun.
    - **minJavaVersion**: An integer specifying the minimum major java version a server requires to run, used when exactJavaVersion is 0, the server then runs with the oldest installed Java that is at least this version.
    - **exactJavaVersion**: An integer specifying the major java version the server runs on, it only runs on exactly this version, 0 to use minJavaVersion instead. If it is not installed when the server starts, it is installed then when that needs no password (always on Windows, on Linux when running as root or sudo needs no password), otherwise the server does not start. It is set from the server type when the server is created or updated, so set it again after updating if you changed it.
    - **stopCommand**: A string specifying the command sent to the minecraft server to get it to stop.
- **setup**: An array containing information on how to set up and update the server.
    - **jarPathFunction**: A string/boolean containing some code that returns where mcservers can find the correct jar file that should be put into the servers folder or false if there is no code to run.
    - **installerFunction**: A string/boolean containing some code that is run to install any required server software or false if there is no code to run, the code must return a truthy value on success. It is run in the server's folder again to update the server. If its package has a lastError() function, that says why it failed.
    - **installedFile**: A string/boolean, the file in the server's folder that an installer makes for a version and the server starts from (string replacements work), e.g. Forge's win_args.txt. Creating or updating the server fails if it isn't there after the installer has run. false if there is none.
    - **versionFiles**: An array of name => file or folder in the server's folder that belongs to one version (string replacements work), deleted after updating to another version. Types and version overrides can add to it, e.g. Forge 1.20.3 and newer add their shim jar.
    - **startServerToMakeConfigFiles**: A boolean specifying weather the server should be started during initial setup to generate config files, this does not stop config file modification during setup.
- **abilities**: An array containing what the server can do, things like mods and plugins.
    - **mods**: A boolean specifying weather the server supports mods.
    - **modsLimit**: An integer specifying the limit of mods the server can have.
    - **modsFolder**: A string specifying where to store the mods.
    - **plugins**: A boolean specifying weather the server supports plugins.
    - **pluginsLimit**: An integer specifying the limit of plugins the server can have.
    - **pluginsFolder**: A string specifying where to store the plugins.
    - **datapacks**: A boolean specifying weather the server supports datapacks.
    - **datapacksLimit**: An integer specifying the limit of datapacks the server can have.
    - **datapacksFolder**: A string specifying where to store the datapacks.
    - **resourcepacks**: A boolean specifying weather the server supports resourcepacks.
    - **resourcepacksLimit**: An integer specifying the limit of resourcepacks the server can have.
    - **resourcepacksFolder**: A string specifying where to store the resourcepacks.
- **spec**: An array containing information about the current server type.
    - **hasPropertiesFile**: A boolean specifying weather the server has a standard server.properties file.
    - **hasEula**: A boolean specifying weather the server has a standard eula.txt file.
    - **hasRcon**: A boolean specifying weather the server has Rcon.
    - **defaultPort**: A integer specifying the default port the server has before it is customised.
- **autoBackup**: An array of automatic backup settings, see Backups above.
    - **enabled**: A boolean specifying whether the server is backed up automatically.
    - **time**: A string with the time of day to back up, 24 hour "HH:MM" in the computer's time zone.
    - **keep**: How many automatic backups to keep. **daily**: the newest backup of each of this many days, **weekly**: then the newest of each of this many weeks (Monday to Sunday) before those, **monthly**: then the newest of each of this many months before those. Each only counts backups the ones before didn't keep, e.g. 7, 4 and 6 keep 17 backups going back about 6 months.
    - **maxSizeGB**: The most space the server's automatic backups may use together, the oldest are deleted to stay under it (the newest is always kept), 0 for no limit.
    - **skipIfUnused**: A boolean specifying whether to skip the backup when the server hasn't been started since its last backup.
    - **warnPlayersMinutes**: How many minutes players are warned before a running server is stopped for the backup, can be a fraction e.g. 0.5.
    - **onlineOnly**: When the backups folder is in OneDrive, make every backup but the newest online-only (see Backups), false by default. **onlineOnlyAfterHours**: once a backup is this many hours old, 12 by default.
- **specialSettings**: An array containing information on special settings the server has.

See the serverData example at the bottom of this readme.
<br>

Note: The modsFolder, pluginsFolder, datapacksFolder and resourcepacksFolder can have %worldname% in the string and it will be replaced with the world name the server has.
resourcepacksFolder can also be set to "url" for setting the resourcepack url in the server.properties.

## Special Settings
Special settings can be set in the specialSettings part of serverData, special settings are settings this server has that most dont.
Some special settings are used internally if set such as bind, host and port.
<br>

Each setting needs to have file and format specified, the file is a path relative to the server directory, the format can be json, text, ini, yaml or toml.
The formats that are not text also need a setting path set with a settings style value name, see string replacements note.
A default can also be set that will override the default set in the specialSettingsInfo.json file, this is used for setting custom server port defaults.
<br>

Here is an example of the bind special setting for a waterfall server:

```json
"specialSettings": {
    "bind": {
        "file": "config.yml",
        "format": "yaml",
        "setting": "listeners/0/host"
    }
}
```

---
<br>

# specialSettingsInfo.json
specialSettingsInfo.json is located in the files folder in the mcservers package folder. It contains information on some special settings,
a special setting does not need an entry in this file but it can be useful. Each element in the array is keyed so its name is the special setting
it represents, and its values describe the setting. Each value inside the array is optional. These are not enforced when using specialSetting(),
they are more recommendations or guidelines.

- **desc**: A string containing the decription of the setting.
- **type**: A string containing the data type of the setting, compared against gettype().
- **default**: A default value for the setting, this can be ovewritten with the default inside the specialSetting in the server data.

Type specific options:
<br>

String:

- **pattern**: A string containing a regex to compare the value string to.

Integer or double:

- **min**: An integer/double specifying the minimum value (inclusive) the setting can have.
- **max**: An integer/double specifying the maximum value (inclusive) the setting can have.

---
<br>

# typeInfo.json
typeInfo.json is located in the files folder in the mcservers package folder. It contains all the information on how mcservers should treat specific types of minecraft servers.

## default
default is an array inside typeInfo.json that contains the default serverData applied to all servers on creation.

## types
types is an array inside typeInfo.json where each of its elements are string keyed arrays where the values are overrides for the default serverData.
An elements key is the type of server with optional version and special version seperated with colon where only servers that match or exceed the version will have the override applied,
and multiple types can be put together with a plus. The colons and pluses are optional and you could just specify "forge" or "paper" on its own as the key.
<br>

Here is an example demonstrating all combination things, this override will only apply to forge servers and paper servers that are above 1.21.1.
This translates to all forge servers of any version and paper servers at or above version 1.21.2 have 4096MB of memory rather than the default 2048MB.

```json
"types": {
    "forge+paper:1.21.2": {
        "run": {
            "maxMem": 4096
        }
    }
}
```

Note: The plus seperates the types and the versions attached to those types, so "forge+paper:1.21.2" is seperated to (forge) and (paper 1.21.2 and above), not forge and paper where both are 1.21.2 or above.
If it were "forge:1.21.5+paper:1.21.2" it would apply the overrides for (forge 1.21.5 and above) and (paper 1.21.2 and above).

## getLatest
getlatest is an array inside typeInfo.json and holds the Getlatest Data, this is where mcserver goes to fetch update and version information about server types.
It is similar to the types array where the keys are server types, but only pluses are supported here, the colon version selection is not.
<br>

Data things (their absence means there is no code that does that):
- **version**: A string containing some code that gets the latest minecraft version the server type has and returns it as a string.
- **listVersions**: A string containing some code that returns an array list of the available minecraft versions the server type has.
- **specialVersion**: A string containing some code that gets the latest special version the server type has.
- **specialVersionSuccessType**: A string containing the gettype() of the return success type for specialVersion, the default is string but this can be set to any type, e.g. "integer" for paper build numbers.
- **listSpecialVersions**: A string containing some code that returns an array list of the available special versions the server type has for a specific minecraft version.
- **channels**: An array that contains a list of channels the server type can get updates from, the channels are of type string, the first channel is the default and the order should be most stable to least stable, as the items above the selected channel are included, see the example for papermc below, if beta is selected, that will include beta and any channels above it, which will be beta and stable, so selecting beta simply enables beta releases being available as well as stable.
- **recommendedSpecialVersion**: A string containing some code that returns the special version the type recommends for a Minecraft version (string or integer), or null if there is none, e.g. Forge's recommended builds. It is the default on the website.
- **customArgs**: A string containing some code that gets the recommended custom jvm arguments for the current server type and returns them as a string.
- **exactJavaVersion**: A string containing some code that gets the major java version the server should run on exactly, it should return an integer or numeric string. `mcservers::minecraftJavaVersion('<version>')` gives the Java a Minecraft version is made for, as a long term support version. Types with neither this nor minimumJavaVersion use that too.
- **minimumJavaVersion**: A string containing some code that gets the minimum required major java version that is required to run the server, used for types without exactJavaVersion, it should return a integer or numeric string or float, version numbers with 2 dots do not work here.

Example for servers from papermc:

```json
"getLatest": {
    "velocity+waterfall": {
        "version": "papermc_downloads_api_v3::listVersions('<type>')[0]",
        "listVersions": "papermc_downloads_api_v3::listVersions('<type>')",
        "specialVersion": "max(papermc_downloads_api_v3::listBuilds('<type>','<version>','<channel>'))",
        "specialVersionSuccessType": "integer",
        "listSpecialVersions": "papermc_downloads_api_v3::listBuilds('<type>','<version>','<channel>')",
        "channels": [
            "stable",
            "beta",
            "alpha"
        ],
        "customArgs": "implode(' ', papermc_downloads_api_v3::customJavaInfo('<type>','<version>')['flags']['recommended'])",
        "minimumJavaVersion": "papermc_downloads_api_v3::customJavaInfo('<type>','<version>')['version']['minimum']"
    }
}
```

---
<br>

# Server manager
The server manager is the process that runs inside communicator_server to run and keep track of every aspect of every minecraft server.
The commands are sent via manage() function or using communicator_client customAction with package mcservers, action manage, and the server id, manage command, and extra set as args 0, 1 and 2.
The managers response will be an array with a success set, which is a boolean indicating success in running the command, there is sometimes an error string set which can contain a reason for a false success.

## Commands
- **getStats**: Gets the stats of the specified server, see Server stats below, the stats are sent in a "stats" array sent with the response.
  The manager keeps each server's latest 1000 console lines. The extra data can be an array with **since**, the console line number to send from (0 for all that are kept), then the stats also have **console**: **lines** and **cursor**, the number to send as since next time. Every caller keeps its own cursor, so several pages can show the console at once. With **console** set to false no lines are sent. Without extra data, newoutput has the lines since the last call without extra data, as before.
  The stats also have **backupJob**, the server's waiting or running backup (see backupStatus), or null.
- **start**: Starts a server.
- **stop**: Stops a server.
- **sendCommand**: Sends a minecraft server console command to a server, this requires the extra data in the command to be a string of the command that will be sent to the server.
- **backup**: Makes a backup of a stopped server, the extra data can optionally be a string specifying a specific backup name, otherwise the backup name will be manual-[date]_[time]. When the backup finishes successfully the backup name is saved as latest in the server's backupState.json. The response includes the backup name.
- **queueBackup**: Queues a backup that stops the server first if it is running and starts it again afterwards. The extra data can be an array with:
  - **name** (optional, letters, numbers, - and _).
  - **delaySeconds**: back up this long from now, whether or not the server is running. Or **warnSeconds**: how long a running server's players are warned first (10 by default), a stopped server is backed up straight away.
  - **message**: said to players as the first warning instead of "The server is restarting for a backup in ...". Reminders follow at 30, 10, 5 and 1 minutes and 10 seconds.

  Waiting for its time doesn't hold up other servers' backups, only the stopping and backing up is done one server at a time.
  A backup, restore or update that is only waiting so players can be warned (warnSeconds, or an automatic backup's warnPlayersMinutes) goes ahead straight away if the server is stopped meanwhile. One waiting for delaySeconds still waits.
  Turning automatic backups off (setAutoBackupSettings) cancels an automatic backup that hasn't started yet.
- **queueRestore**: Restores one of the server's backups on this PC, see Backups. The extra data is an array with **backup** (its name), **backupFirst** (back up the server as it is now first, true by default), **keepBackup** (true by default) and **warnSeconds** (10 by default). Its job's phases are those of a backup, then restoring (extracting) and cleaning (deleting the replaced files), and the server's state is "restoring" while it is extracted. Its result in backupStatus's lastResult has **kind** "restore", **beforeName** (the backup made first) and **warnings**, such as the backup having a different port.
- **queueUpdate**: Updates the server to another version, see Updating servers. The extra data is an array with **version**, **specialVersion** (the latest build of the version if left out), **backupFirst** (true by default) and **warnSeconds** (10 by default). A build that isn't one of the version's is refused. Its job's phases are those of a backup, then updating while an installer runs. Its result in backupStatus's lastResult has **kind** "update", **name** (the version, e.g. "1.21.1 (21.1.77)"), **beforeName** and **warnings**.
- **cancelBackup**: Cancels the server's queued backup, restart, restore or update, if it hasn't started stopping the server yet. Players who were warned are told.
- **setSettings**: Changes the server's main settings, see Settings. The extra data is key => value. The response has **changed**, **restartNeeded**, **reloaded** and **proxies**.
- **whitelistSet**: Changes the server's whitelist. The extra data is an array with any of **add** (a list of ['uuid', 'name']), **remove** (a list of UUIDs) and **enabled** (bool). A running server is told with `whitelist on/off` and `whitelist reload` (`globalwhitelist reload` for a proxy). The response has **changed**, **reloaded** and the new **whitelist**.
- **queueRestart**: Stops the server and starts it again, with the same warnings as backups. The extra data can be an array with **warnSeconds** (10 by default) and **message**. Proxies have no say command, so their players aren't warned.
- **proxyRoutes**, **proxySaveRoutes**, **proxyChecks**, **proxyFix**: For a Velocity proxy, see Proxies above. proxySaveRoutes takes ['routes', 'default' (a list of servers), 'keep'] and reloads a running proxy, its response lists servers that need a restart for server-ip as **restartNeeded**. proxyChecks also says when a running server's settings changed since it started. proxyFix takes ['fix', 'server'] and its response has **restart**, the id of a running server that needs a restart for the fix, or null.
- **backupStatus**: Gets the server's queued or running backup as **job** (kind, name, auto, phase, message, startAt, secondsLeft and waitingForAnotherBackup, or null) and how its last queued backup, restart, restore or update went as **lastResult** (kind, name, success, error and time, or null). The kind is backup, restart, restore or update. The phase is waiting (until startAt), queued (time is up, waiting for another server's backup or for the server to finish starting), stopping or backup, then restoring and cleaning for restores and updating for updates.
- **kill**: Kills the minecraft server process or the backup process, whichever is running, if both are somehow running, it will kill the minecraft server first and a second go will be needed to get the backup process.

## Server stats
Server stats is the data sent back from the server manager in the "stats" array in the response.
- **state**: A string containing the servers state, it can be stopped, starting, online, stopping, backup, restoring or updating (moving on the main PC). getManagerStates also lists servers being made in the background as installing, with **creating** set to true.
- **pid**: An integer specifying the pid of the minecraft server, or a string "unknown" if the minecraft server does not have a pid.
- **cpu**: An integer specifying the cpu percentage the minecraft server is currently using.
- **memory**: An integer specifying how much memory in MB the minecraft server is currently using.
- **newoutput**: A string containing the new messages since the last time getStats was run.
- **lastStart**: An integer specifying the last time the server was started in unix time stamp.
- **lastStop**: An integer specifying the last time the server was stopped in unix time stamp.
- **lastPingResult**: A boolean containing the result of the last ping to the minecraft servers port.
- **lastRconPingResult**: A boolean containing the result of the last Rcon ping to the minecraft server.
- **lastPingCheck**: An integer specifying the last time pings were sent out in unix time stamp.

---
<br>

# Server Data example
Here is an example of the mcserversInfo.json file that holds the server data for a paper 1.21.11 server:

```json
{
    "configVersion": 2,
    "name": "Paper Server 2026-02-23 13:53:53",
    "version": {
        "type": "paper",
        "version": "1.21.11",
        "specialVersion": 117
    },
    "run": {
        "maxMem": 2048,
        "minMem": 0,
        "hideGui": true,
        "jarFile": "paper-1.21.11-117.jar",
        "customArgsOverwriteRun": false,
        "customArgs": "-XX:+AlwaysPreTouch -XX:+DisableExplicitGC -XX:+ParallelRefProcEnabled -XX:+PerfDisableSharedMem -XX:+UnlockExperimentalVMOptions -XX:+UseG1GC -XX:G1HeapRegionSize=8M -XX:G1HeapWastePercent=5 -XX:G1MaxNewSizePercent=40 -XX:G1MixedGCCountTarget=4 -XX:G1MixedGCLiveThresholdPercent=90 -XX:G1NewSizePercent=30 -XX:G1RSetUpdatingPauseTimePercent=5 -XX:G1ReservePercent=20 -XX:InitiatingHeapOccupancyPercent=15 -XX:MaxGCPauseMillis=200 -XX:MaxTenuringThreshold=1 -XX:SurvivorRatio=32",
        "minJavaVersion": 21,
        "exactJavaVersion": 21,
        "stopCommand": "stop"
    },
    "setup": {
        "jarPathFunction": "papermc_downloads_api_v3::jarPath('<type>', '<version>', <specialversion>);",
        "installerFunction": false,
        "startServerToMakeConfigFiles": false
    },
    "abilities": {
        "mods": false,
        "modsLimit": 0,
        "modsFolder": "mods",
        "plugins": true,
        "pluginsLimit": 0,
        "pluginsFolder": "plugins",
        "datapacks": true,
        "datapacksLimit": 0,
        "datapacksFolder": "%worldname%\/datapacks",
        "resourcepacks": true,
        "resourcepacksLimit": 1,
        "resourcepacksFolder": "url"
    },
    "spec": {
        "hasPropertiesFile": true,
        "hasEula": true,
        "hasRcon": true,
        "defaultPort": 25565
    },
    "autoBackup": {
        "enabled": true,
        "time": "04:00",
        "days": ["mon", "tue", "wed", "thu", "fri", "sat", "sun"],
        "keep": {
            "daily": 3,
            "weekly": 1,
            "monthly": 0
        },
        "maxSizeGB": 0,
        "skipIfUnused": true,
        "warnPlayersMinutes": 5,
        "onlineOnly": false,
        "onlineOnlyAfterHours": 12
    },
    "specialSettings": []
}
```
