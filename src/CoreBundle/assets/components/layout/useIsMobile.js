import { Grid } from "antd";

/**
 * Whether the screen is a phone: narrower than antd's `sm` (576px). False until antd knows the width, so that a desktop
 * never draws the phone layout first.
 */
export default function useIsMobile() {
    return Grid.useBreakpoint().sm === false;
}
