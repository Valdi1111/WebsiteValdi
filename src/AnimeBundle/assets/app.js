import AppRoot from "@CoreBundle/components/layout/AppRoot";
import App from "@AnimeBundle/components/App";
import { SERIES_LIBRARY } from "@AnimeBundle/components/libraryPaths";
import {createRoot} from "react-dom/client";
import React from "react";

const rootElement = document.getElementById('root');

// Keys of the libraries that exist (rendered by AnimeBundle IndexController): the films one only when it is configured
let libraries;
try {
    libraries = JSON.parse(rootElement.dataset.libraries);
} catch {
    libraries = [SERIES_LIBRARY];
}

createRoot(rootElement).render(<AppRoot><App libraries={libraries}/></AppRoot>);