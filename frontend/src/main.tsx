import "./index.css";
import "./App.css";
import { installDomResilience } from "@/lib/domResilience";
import { mountApp } from "@/app/mountApp";
import AppRoot from "@/app/AppRoot";

// Must run before React renders: it is what keeps the page alive when a
// translation feature or extension edits a node React owns.
installDomResilience();

mountApp(<AppRoot />);
