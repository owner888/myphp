<?php

declare(strict_types=1);

namespace MyPHP\Plugins\Chromium;

/** @internal Native CEF event ABI; committed and same-document address events remain distinct. */
enum PageEventKind: int
{
    case Address = 1;
    case Title = 2;
    case Commit = 3;
    case Finish = 4;
    case Fail = 5;
    case Loading = 6;
    case Closed = 7;
    case NewTab = 8;
    case FindResult = 9;
    case DownloadRequest = 10;
    case DownloadUpdate = 11;
    case Favicon = 12;
    case SiteDataCleared = 13;
    case PermissionAsked = 14;
    case PermissionCanceled = 15;
    case AuthAsked = 16;
    case AuthCanceled = 17;
    case FileSelectionAsked = 18;
    case FileSelectionCanceled = 19;
    case StatusMessage = 20;
    case PermissionRefused = 21;
    case Focus = 22;
    case MouseDown = 23;
    case TopColor = 24;
    case Gone = 25;
    case Audible = 26;
    case WindowOpen = 27; // a popup Chromium made with its opener: request its page id, received and total its size
    case PictureInPicture = 28; // a video into or out of picture in picture: code 1 in it, flags 1 when it plays
    case PasswordPrompt = 29; // Chromium save/update password prompt: request id, flags=isUpdate, url=origin, text=JSON
    case PasswordPromptCanceled = 30; // pending password prompt invalidated on close/navigation
    case ManagePasswords = 31; // user clicked "Manage passwords..." in Chromium autofill popup
    case WebStoreInstallFinished = 32;
}
