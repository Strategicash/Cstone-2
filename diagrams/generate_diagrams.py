"""
Generate publication-ready, grayscale context and data-flow diagrams for the
FitX capstone audit.

Outputs (all 300 DPI, white background):
  01_context_diagram.png
  02_dfd_auth_registration.png
  03_dfd_per_role_member.png
  03_dfd_per_role_admin.png
  03_dfd_per_role_staff.png
  03_dfd_per_role_coach.png

The diagrams are based on the verified PHP/MySQL/Flutter implementation, not on
the aspirational text in earlier capstone drafts. Dashed arrows are proposed or
pending flows; dashed borders mark legacy code that exists but falls outside the
Capstone 1 scope.
"""

from __future__ import annotations

import textwrap
from pathlib import Path

import matplotlib

matplotlib.use("Agg")
import matplotlib.pyplot as plt
from matplotlib.lines import Line2D
from matplotlib.patches import Ellipse, FancyArrowPatch, FancyBboxPatch

OUT = Path(__file__).resolve().parent

# ---------------------------------------------------------------------------
# Palette and typography
# ---------------------------------------------------------------------------
BG = "#FFFFFF"
FILL = "#F3F4F6"
FILL_DARK = "#E5E7EB"
INK = "#111827"
MUTED = "#374151"
LINE = "#6B7280"
FAINT = "#9CA3AF"
WHITE = "#FFFFFF"

TITLE_SIZE = 21
SUBTITLE_SIZE = 10.5
ENTITY_SIZE = 11.5
ENTITY_SUB_SIZE = 8.4
PROCESS_TITLE_SIZE = 10.2
PROCESS_BODY_SIZE = 7.8
STORE_TITLE_SIZE = 8.4
STORE_TABLE_SIZE = 7.2
ARROW_LABEL_SIZE = 7.9
NOTE_SIZE = 7.8


def wrap(text: str, width: int) -> str:
    return "\n".join(textwrap.wrap(text, width=width))


def setup_figure(title: str, subtitle: str, figsize=(24, 15.2)):
    fig, ax = plt.subplots(figsize=figsize)
    fig.patch.set_facecolor(BG)
    ax.set_facecolor(BG)
    ax.set_xlim(0, 24)
    ax.set_ylim(0, figsize[1])
    ax.axis("off")
    ax.text(
        0.45,
        figsize[1] - 0.45,
        title,
        ha="left",
        va="top",
        fontsize=TITLE_SIZE,
        fontweight="bold",
        color=INK,
    )
    ax.text(
        0.45,
        figsize[1] - 0.95,
        subtitle,
        ha="left",
        va="top",
        fontsize=SUBTITLE_SIZE,
        color=MUTED,
    )
    ax.plot(
        [0.45, 23.55],
        [figsize[1] - 1.18, figsize[1] - 1.18],
        color=FAINT,
        lw=0.8,
        zorder=1,
    )
    return fig, ax


def rounded_box(
    ax,
    x,
    y,
    w,
    h,
    face=FILL,
    edge=INK,
    lw=1.25,
    dashed=False,
    rounding=0.10,
    zorder=2,
):
    patch = FancyBboxPatch(
        (x, y),
        w,
        h,
        boxstyle=f"round,pad=0.0,rounding_size={rounding}",
        linewidth=lw,
        edgecolor=edge,
        facecolor=face,
        linestyle=(0, (4, 3)) if dashed else "solid",
        zorder=zorder,
    )
    ax.add_patch(patch)
    return patch


def entity(ax, x, y, w, h, title, subtitle="", legacy=False, dashed_flow_note=None):
    rounded_box(ax, x, y, w, h, face=FILL, edge=INK, lw=1.5, dashed=legacy)
    ax.text(
        x + w / 2,
        y + h - 0.30,
        title,
        ha="center",
        va="top",
        fontsize=ENTITY_SIZE,
        fontweight="bold",
        color=INK,
    )
    if subtitle:
        ax.text(
            x + w / 2,
            y + h - 0.62,
            subtitle,
            ha="center",
            va="top",
            fontsize=ENTITY_SUB_SIZE,
            color=MUTED,
            linespacing=1.18,
        )
    if legacy:
        ax.text(
            x + w / 2,
            y + 0.13,
            "legacy / outside Capstone 1 scope",
            ha="center",
            va="bottom",
            fontsize=7.2,
            style="italic",
            color=LINE,
        )
    if dashed_flow_note:
        ax.text(
            x + w / 2,
            y - 0.18,
            dashed_flow_note,
            ha="center",
            va="top",
            fontsize=7.0,
            style="italic",
            color=LINE,
        )


def process(
    ax,
    x,
    y,
    w,
    h,
    number,
    title,
    body,
    dashed=False,
    body_width=46,
    title_size=PROCESS_TITLE_SIZE,
):
    rounded_box(ax, x, y, w, h, face=FILL, edge=INK, lw=1.4, dashed=dashed)
    badge_w = 0.66
    badge_h = 0.30
    rounded_box(
        ax,
        x + 0.14,
        y + h - 0.43,
        badge_w,
        badge_h,
        face=INK,
        edge=INK,
        lw=0.8,
        rounding=0.05,
        zorder=4,
    )
    ax.text(
        x + 0.14 + badge_w / 2,
        y + h - 0.43 + badge_h / 2,
        number,
        ha="center",
        va="center",
        fontsize=7.7,
        fontweight="bold",
        color=WHITE,
        zorder=5,
    )
    ax.text(
        x + 0.92,
        y + h - 0.28,
        title,
        ha="left",
        va="top",
        fontsize=title_size,
        fontweight="bold",
        color=INK,
        zorder=5,
    )
    ax.text(
        x + 0.18,
        y + h - 0.62,
        wrap(body, body_width),
        ha="left",
        va="top",
        fontsize=PROCESS_BODY_SIZE,
        color=MUTED,
        linespacing=1.18,
        zorder=5,
    )


def store(ax, x, y, w, h, number, label, tables, dashed=False, title_size=STORE_TITLE_SIZE, table_size=STORE_TABLE_SIZE):
    # Gane-Sarson style store: open rectangle with a double left edge.
    rounded_box(ax, x, y, w, h, face=WHITE, edge=INK, lw=1.15, dashed=dashed, rounding=0.02)
    ax.plot([x + 0.08, x + 0.08], [y + 0.04, y + h - 0.04], color=INK, lw=0.7, zorder=4)
    ax.plot([x + 0.15, x + 0.15], [y + 0.04, y + h - 0.04], color=INK, lw=0.7, zorder=4)
    badge_w = 0.58
    badge_h = 0.22
    rounded_box(
        ax,
        x + 0.22,
        y + h - 0.28,
        badge_w,
        badge_h,
        face=INK,
        edge=INK,
        lw=0.6,
        rounding=0.03,
        zorder=5,
    )
    ax.text(
        x + 0.22 + badge_w / 2,
        y + h - 0.28 + badge_h / 2,
        number,
        ha="center",
        va="center",
        fontsize=7.0,
        fontweight="bold",
        color=WHITE,
        zorder=6,
    )
    ax.text(
        x + 0.86,
        y + h - 0.18,
        label,
        ha="left",
        va="top",
        fontsize=title_size,
        fontweight="bold",
        color=INK,
        zorder=6,
    )
    ax.text(
        x + 0.24,
        y + 0.10,
        tables,
        ha="left",
        va="bottom",
        fontsize=table_size,
        style="italic",
        color=MUTED,
        zorder=6,
    )


def arrow(
    ax,
    start,
    end,
    label=None,
    dashed=False,
    both=False,
    rad=0.0,
    lw=1.2,
    color=INK,
    label_pos=0.5,
    label_offset=(0.0, 0.0),
    fontsize=ARROW_LABEL_SIZE,
    label_width=30,
    zorder=3,
):
    style = "<|-|>" if both else "-|>"
    patch = FancyArrowPatch(
        start,
        end,
        arrowstyle=style,
        mutation_scale=10,
        linewidth=lw,
        color=color,
        linestyle=(0, (4, 3)) if dashed else "solid",
        shrinkA=3,
        shrinkB=3,
        connectionstyle=f"arc3,rad={rad}",
        zorder=zorder,
    )
    ax.add_patch(patch)
    if label:
        lx = start[0] + (end[0] - start[0]) * label_pos + label_offset[0]
        ly = start[1] + (end[1] - start[1]) * label_pos + label_offset[1]
        ax.text(
            lx,
            ly,
            wrap(label, label_width),
            ha="center",
            va="center",
            fontsize=fontsize,
            color=MUTED,
            linespacing=1.12,
            bbox=dict(facecolor=WHITE, edgecolor="none", pad=0.8, alpha=0.93),
            zorder=6,
        )


def poly_arrow(
    ax,
    points,
    label=None,
    dashed=False,
    lw=1.2,
    color=INK,
    label_xy=None,
    fontsize=ARROW_LABEL_SIZE,
    label_width=30,
    zorder=3,
):
    xs = [p[0] for p in points]
    ys = [p[1] for p in points]
    if len(points) > 2:
        ax.plot(
            xs[:-1],
            ys[:-1],
            color=color,
            lw=lw,
            linestyle=(0, (4, 3)) if dashed else "solid",
            solid_capstyle="round",
            zorder=zorder,
        )
    head = FancyArrowPatch(
        points[-2],
        points[-1],
        arrowstyle="-|>",
        mutation_scale=10,
        linewidth=lw,
        color=color,
        linestyle=(0, (4, 3)) if dashed else "solid",
        shrinkA=0,
        shrinkB=0,
        zorder=zorder + 1,
    )
    ax.add_patch(head)
    if label:
        lx, ly = label_xy if label_xy is not None else points[-1]
        ax.text(
            lx,
            ly,
            wrap(label, label_width),
            ha="center",
            va="center",
            fontsize=fontsize,
            color=MUTED,
            linespacing=1.12,
            bbox=dict(facecolor=WHITE, edgecolor="none", pad=0.8, alpha=0.93),
            zorder=6,
        )


def note_box(ax, x, y, w, h, title, lines, dashed=False):
    rounded_box(ax, x, y, w, h, face=WHITE, edge=FAINT, lw=0.9, dashed=dashed, rounding=0.06)
    ax.text(
        x + 0.16,
        y + h - 0.16,
        title,
        ha="left",
        va="top",
        fontsize=8.4,
        fontweight="bold",
        color=INK,
    )
    ax.text(
        x + 0.16,
        y + h - 0.42,
        "\n".join(lines),
        ha="left",
        va="top",
        fontsize=NOTE_SIZE,
        color=MUTED,
        linespacing=1.22,
    )


def legend(ax, x, y, items):
    """items: list of (kind, label), kind in {solid, dashed, legacy, process}."""
    cx = x
    for kind, label in items:
        if kind == "solid":
            ax.add_line(Line2D([cx, cx + 0.45], [y, y], color=INK, lw=1.2))
            ax.text(cx + 0.55, y, label, ha="left", va="center", fontsize=8.4, color=MUTED)
            cx += 0.55 + 0.095 * len(label) + 0.55
        elif kind == "dashed":
            ax.add_line(
                Line2D([cx, cx + 0.45], [y, y], color=INK, lw=1.2, linestyle=(0, (4, 3)))
            )
            ax.text(cx + 0.55, y, label, ha="left", va="center", fontsize=8.4, color=MUTED)
            cx += 0.55 + 0.095 * len(label) + 0.55
        elif kind == "legacy":
            rounded_box(
                ax,
                cx,
                y - 0.13,
                0.40,
                0.26,
                face=FILL,
                edge=INK,
                lw=1.0,
                dashed=True,
                rounding=0.04,
            )
            ax.text(cx + 0.50, y, label, ha="left", va="center", fontsize=8.4, color=MUTED)
            cx += 0.50 + 0.095 * len(label) + 0.55
        elif kind == "process":
            rounded_box(
                ax,
                cx,
                y - 0.13,
                0.40,
                0.26,
                face=FILL,
                edge=INK,
                lw=1.0,
                dashed=False,
                rounding=0.04,
            )
            ax.text(cx + 0.50, y, label, ha="left", va="center", fontsize=8.4, color=MUTED)
            cx += 0.50 + 0.095 * len(label) + 0.55


# ---------------------------------------------------------------------------
# 01 - Context diagram
# ---------------------------------------------------------------------------
def draw_context():
    fig, ax = setup_figure(
        "Figure 1. Context Diagram - FitX Membership and RFID Access Management System",
        "Verified against the current Flutter app, PHP APIs, staff panel, and MySQL schema (red_iron).",
        figsize=(24, 15.2),
    )

    cx, cy = 12.0, 7.55
    system_w, system_h = 6.7, 3.9
    system = Ellipse(
        (cx, cy),
        system_w,
        system_h,
        facecolor=FILL,
        edgecolor=INK,
        linewidth=2.0,
        zorder=2,
    )
    ax.add_patch(system)
    ax.text(
        cx,
        cy + 0.70,
        "FitX Membership &\nAccess Management System",
        ha="center",
        va="center",
        fontsize=15.5,
        fontweight="bold",
        color=INK,
        linespacing=1.15,
        zorder=3,
    )
    ax.text(
        cx,
        cy - 0.55,
        "Flutter member app  |  PHP APIs\nRFID kiosk  |  staff/admin panel  |  MySQL",
        ha="center",
        va="center",
        fontsize=8.8,
        color=MUTED,
        linespacing=1.25,
        zorder=3,
    )

    # External entities
    entity(ax, 1.55, 11.8, 5.0, 1.45, "Google Identity", "OAuth 2.0 / OpenID Connect\nID token verification")
    entity(ax, 9.5, 11.8, 5.0, 1.45, "Xendit", "Hosted checkout\npayment webhook")
    entity(ax, 17.45, 11.8, 5.0, 1.45, "RFID Kiosk / USB Reader", "Front-desk card tap\nkeyboard-emulation input")

    entity(ax, 1.0, 6.45, 4.6, 1.65, "Member", "Flutter mobile app (Android)")
    entity(ax, 18.4, 9.55, 4.9, 1.35, "OpenFoodFacts", "Barcode / product lookup", legacy=True)
    entity(ax, 18.4, 4.20, 4.9, 1.35, "Coach", "Coach web portal", legacy=True)

    entity(ax, 3.55, 1.15, 5.0, 1.50, "Admin", "Full staff-panel access")
    entity(ax, 9.55, 1.15, 5.0, 1.50, "Member Web Portal", "Legacy browser pages")
    entity(ax, 15.55, 1.15, 5.0, 1.50, "Staff", "Permission-scoped panel\n(RBAC)")

    # Main verified flows
    arrow(
        ax,
        (5.6, 7.30),
        (8.65, 7.30),
        "register / sign in\nmembership | plans | payments\ncheck-ins | renewal banner",
        both=True,
        rad=-0.02,
        label_pos=0.50,
        label_offset=(0.0, 0.95),
    )
    arrow(
        ax,
        (18.4, 4.85),
        (15.35, 6.55),
        "clients | plans | messages\nprogress | schedule",
        both=True,
        label_pos=0.50,
        label_offset=(0.0, 0.55),
    )
    arrow(
        ax,
        (18.4, 10.15),
        (15.0, 8.55),
        "barcode lookup\ncached product",
        both=True,
        label_pos=0.50,
        label_offset=(0.0, 0.50),
    )
    arrow(
        ax,
        (6.1, 10.35),
        (9.75, 9.45),
        "verify ID token\nreturn verified claims",
        both=True,
        label_pos=0.50,
        label_offset=(0.0, 0.40),
    )
    arrow(
        ax,
        (10.5, 9.40),
        (10.4, 11.80),
        "invoice request",
        label_pos=0.48,
        label_offset=(-0.85, 0.0),
    )
    arrow(
        ax,
        (12.0, 11.80),
        (11.4, 9.40),
        "paid webhook\n(token-verified)",
        label_pos=0.52,
        label_offset=(0.90, 0.0),
    )
    arrow(
        ax,
        (19.75, 11.80),
        (14.45, 9.45),
        "card UID\nfive kiosk outcomes",
        both=True,
        label_pos=0.50,
        label_offset=(0.0, 0.55),
    )
    arrow(
        ax,
        (12.0, 5.60),
        (12.0, 2.65),
        "login / register\nview membership, visits, payments",
        both=True,
        label_pos=0.50,
        label_offset=(2.15, 0.0),
    )
    arrow(
        ax,
        (9.0, 5.75),
        (6.5, 2.65),
        "manage members | payments\nRFID | access codes\nreports | settings | staff",
        both=True,
        label_pos=0.50,
        label_offset=(-1.15, 0.05),
    )
    arrow(
        ax,
        (14.85, 5.75),
        (17.75, 2.65),
        "permission-scoped members,\npayments, check-ins, reports",
        both=True,
        label_pos=0.50,
        label_offset=(1.10, 0.05),
    )

    # Proposed / pending flows
    arrow(
        ax,
        (8.70, 6.55),
        (5.60, 6.45),
        "push / SMS / email reminder\n+ expired-state Renew action\n(proposed)",
        dashed=True,
        label_pos=0.50,
        label_offset=(0.0, -0.75),
        fontsize=7.4,
    )
    arrow(
        ax,
        (17.9, 2.65),
        (15.0, 6.05),
        "pending: permission-consistent\nstaff kiosk / access-code API",
        dashed=True,
        label_pos=0.50,
        label_offset=(2.65, -0.95),
        fontsize=6.8,
        label_width=28,
    )

    note_box(
        ax,
        0.45,
        0.15,
        12.8,
        0.95,
        "Boundary note",
        [
            "Staff is implemented (role + gym_settings RBAC) but the Chapter 4 draft lists only Member, Admin, and the RFID Kiosk.",
            "Coach and OpenFoodFacts are reachable in the current code; they are legacy modules outside the Capstone 1 scope.",
        ],
    )
    legend(
        ax,
        13.55,
        0.44,
        [
            ("solid", "implemented & verified"),
            ("dashed", "proposed / pending"),
            ("legacy", "legacy / out of scope"),
        ],
    )

    fig.savefig(OUT / "01_context_diagram.png", dpi=300, facecolor=BG, bbox_inches="tight", pad_inches=0.15)
    plt.close(fig)


# ---------------------------------------------------------------------------
# 02 - Authentication, registration, and role verification
# ---------------------------------------------------------------------------
def draw_auth():
    fig, ax = setup_figure(
        "Figure 2. Level 1 DFD - Registration, Authentication, and Role Verification",
        "Single-use access codes, email/password, Google sign-in, staff throttling, bearer tokens, and RBAC.",
        figsize=(24, 16),
    )

    # 1.0 Registration with an access code
    entity(ax, 0.45, 12.75, 3.60, 1.15, "Member", "Mobile app + web portal")
    process(
        ax,
        5.35,
        12.10,
        6.50,
        1.90,
        "1.0",
        "Register member with access code",
        "Validate an unused 8-character code in a transaction; create a member on the basic tier; mark the code used; issue a 30-day bearer token.",
        body_width=54,
    )
    store(ax, 13.30, 13.46, 4.20, 0.66, "1.1", "Access codes", "access_codes")
    store(ax, 13.30, 12.72, 4.20, 0.66, "1.2", "Users", "users")
    store(ax, 13.30, 11.98, 4.20, 0.66, "1.3", "API tokens", "api_tokens")

    arrow(
        ax,
        (4.05, 13.35),
        (5.35, 13.35),
        "access code +\ncredentials / token",
        both=True,
        label_pos=0.50,
        label_offset=(0.0, -0.22),
        fontsize=6.6,
        label_width=16,
    )
    arrow(ax, (11.85, 13.70), (13.30, 13.75), "validate / lock", label_pos=0.50, label_offset=(0.0, 0.13), fontsize=6.3, label_width=14)
    arrow(ax, (11.85, 13.00), (13.30, 13.01), "insert member", label_pos=0.50, label_offset=(0.0, 0.13), fontsize=6.3, label_width=14)
    arrow(ax, (11.85, 12.30), (13.30, 12.27), "issue token", label_pos=0.50, label_offset=(0.0, 0.13), fontsize=6.3, label_width=14)

    # 2.0 Member / coach sign-in
    entity(ax, 0.45, 10.65, 3.60, 0.85, "Member", "email / password")
    entity(ax, 0.45, 9.70, 3.60, 0.85, "Google Identity", "ID token issuer")
    entity(ax, 0.45, 8.65, 3.60, 1.00, "Coach", "", legacy=True)
    process(
        ax,
        5.35,
        8.65,
        6.50,
        2.10,
        "2.0",
        "Sign in member or coach",
        "Email/password: reject admin accounts. Google: verify the ID token and require an access code for a new account. Return token + expiry status.",
        body_width=54,
    )
    store(ax, 13.30, 10.13, 4.20, 0.62, "2.1", "Access codes", "access_codes")
    store(ax, 13.30, 9.45, 4.20, 0.62, "2.2", "Users", "users")
    store(ax, 13.30, 8.77, 4.20, 0.62, "2.3", "API tokens", "api_tokens")
    store(ax, 13.30, 8.09, 4.20, 0.62, "2.4", "Payments / expiry", "payments")

    arrow(
        ax,
        (4.05, 11.05),
        (5.35, 11.05),
        "email + password\n/ token",
        both=True,
        label_pos=0.50,
        label_offset=(0.0, 0.22),
        fontsize=6.5,
        label_width=14,
    )
    arrow(
        ax,
        (4.05, 10.10),
        (5.35, 10.10),
        "ID token / claims",
        both=True,
        label_pos=0.50,
        label_offset=(0.0, 0.20),
        fontsize=6.5,
        label_width=14,
    )
    arrow(
        ax,
        (4.05, 9.15),
        (5.35, 9.25),
        "legacy coach login",
        label_pos=0.50,
        label_offset=(0.0, 0.18),
        fontsize=6.3,
        label_width=14,
    )
    arrow(ax, (11.85, 10.45), (13.30, 10.44), "read / mark code", label_pos=0.50, label_offset=(0.0, 0.13), fontsize=6.2, label_width=14)
    arrow(ax, (11.85, 9.85), (13.30, 9.76), "read credentials", label_pos=0.50, label_offset=(0.0, 0.13), fontsize=6.2, label_width=14)
    arrow(ax, (11.85, 9.10), (13.30, 9.08), "issue token", label_pos=0.50, label_offset=(0.0, 0.13), fontsize=6.3, label_width=14)
    arrow(ax, (11.85, 8.75), (13.30, 8.40), "read expiry", label_pos=0.50, label_offset=(0.0, 0.13), fontsize=6.3, label_width=14)

    # 3.0 Staff / admin sign-in
    entity(ax, 0.45, 5.95, 3.60, 1.15, "Admin / Staff", "Staff panel at /staff")
    process(
        ax,
        5.35,
        5.15,
        6.50,
        2.00,
        "3.0",
        "Sign in staff or admin",
        "CSRF token, 5 failed attempts per IP per 15 minutes, session ID regeneration, and role check for admin/staff only.",
        body_width=54,
    )
    store(ax, 13.30, 6.53, 4.20, 0.62, "3.1", "Users", "users")
    store(ax, 13.30, 5.85, 4.20, 0.62, "3.2", "Login attempts", "login_attempts")
    store(ax, 13.30, 5.17, 4.20, 0.62, "3.3", "Settings / RBAC", "gym_settings")

    arrow(
        ax,
        (4.05, 6.45),
        (5.35, 6.45),
        "email + password + CSRF\n/ session",
        both=True,
        label_pos=0.50,
        label_offset=(0.0, 0.28),
        fontsize=6.4,
        label_width=16,
    )
    arrow(ax, (11.85, 6.90), (13.30, 6.84), "read staff / admin", label_pos=0.50, label_offset=(0.0, 0.13), fontsize=6.2, label_width=14)
    arrow(ax, (11.85, 6.15), (13.30, 6.16), "write failure", label_pos=0.50, label_offset=(0.0, 0.13), fontsize=6.3, label_width=14)
    arrow(ax, (11.85, 5.50), (13.30, 5.48), "read permissions", label_pos=0.50, label_offset=(0.0, 0.13), fontsize=6.2, label_width=14)

    # 4.0 Session / token verification and RBAC
    process(
        ax,
        5.35,
        1.55,
        10.00,
        2.25,
        "4.0",
        "Verify session / bearer token and enforce role permissions; expire or clear credentials",
        "Web: staff/guard.php + staff/rbac.php. API: auth.php hashes the bearer token, joins users, checks 30-day expiry, and resolves the acting member (members are self-only; admin/coach may target others). Reads tokens written by 1.0/2.0 and the web session/role from 3.0. Web logout destroys the session; mobile logout only clears the in-memory token.",
        body_width=96,
    )
    store(ax, 16.50, 3.09, 4.10, 0.66, "4.1", "Users", "users")
    store(ax, 16.50, 2.35, 4.10, 0.66, "4.2", "API tokens", "api_tokens")
    store(ax, 16.50, 1.61, 4.10, 0.66, "4.3", "Settings / RBAC", "gym_settings")

    arrow(ax, (8.60, 5.15), (8.60, 3.80), "session / role", label_pos=0.50, label_offset=(0.75, 0.0), fontsize=6.7)
    arrow(ax, (15.35, 3.40), (16.50, 3.42), "read user / role", label_pos=0.50, label_offset=(0.0, 0.13), fontsize=6.2, label_width=14)
    arrow(ax, (15.35, 2.70), (16.50, 2.68), "verify / expire token", label_pos=0.50, label_offset=(0.0, 0.13), fontsize=6.0, label_width=16)
    arrow(ax, (15.35, 1.95), (16.50, 1.94), "read permissions", label_pos=0.50, label_offset=(0.0, 0.13), fontsize=6.2, label_width=14)

    poly_arrow(
        ax,
        [
            (9.80, 8.65),
            (9.80, 8.00),
            (17.85, 8.00),
            (17.85, 4.15),
            (15.10, 4.15),
            (15.10, 3.80),
        ],
        "bearer token used on\nlater API calls",
        label_xy=(19.35, 6.20),
        fontsize=6.6,
        label_width=18,
    )

    note_box(
        ax,
        0.45,
        0.12,
        17.9,
        0.95,
        "Verified authentication gaps (not drawn as proposed flows to keep the DFD readable)",
        [
            "Google sign-up cannot send an access code from the current login screen, so an unknown Google user is blocked before registration.",
            "Mobile logout only clears the in-memory token; the api_tokens row is not revoked. Tokens last 30 days and there is no refresh/revocation endpoint.",
            "api_login.php blocks admin but not coach/staff, so a coach/staff account can mint a bearer token. api_get_nutrition_plan.php still allows an unauthenticated member_id fallback.",
        ],
    )

    fig.savefig(OUT / "02_dfd_auth_registration.png", dpi=300, facecolor=BG, bbox_inches="tight", pad_inches=0.15)
    plt.close(fig)


# ---------------------------------------------------------------------------
# Per-role DFDs
# ---------------------------------------------------------------------------
def role_page(
    filename,
    title,
    subtitle,
    role_label,
    role_sub,
    top_processes,
    bottom_processes,
    note_lines,
    note_title="Verified role notes",
    top_count=None,
):
    """
    A role-centred DFD with three process columns. Each process carries its own
    Gane-Sarson store stack beside it, so store arrows never cross other stores.
    Each process is a tuple:
      (number, title, body, [(store_number, store_label, tables, mode), ...])
    mode: "R", "W", or "RW" (store -> process for read; process -> store for write).
    """
    fig, ax = setup_figure(title, subtitle, figsize=(24, 16.0))

    bar_x, bar_w = 1.6, 20.8
    bar_y, bar_h = 7.55, 1.00
    rounded_box(ax, bar_x, bar_y, bar_w, bar_h, face=FILL, edge=INK, lw=1.8, rounding=0.12)
    ax.text(
        bar_x + bar_w / 2,
        bar_y + bar_h - 0.28,
        role_label,
        ha="center",
        va="top",
        fontsize=15.0,
        fontweight="bold",
        color=INK,
    )
    ax.text(
        bar_x + bar_w / 2,
        bar_y + 0.28,
        role_sub,
        ha="center",
        va="center",
        fontsize=8.7,
        color=MUTED,
    )

    columns = [0.55, 8.15, 15.75]
    proc_w = 4.50
    store_w = 2.35
    store_gap_x = 0.65
    proc_h = 2.10
    top_proc_y = 10.35
    bottom_proc_y = 4.45

    def draw_process_group(processes, y):
        store_h = 0.62
        store_gap = 0.06
        for idx, proc_def in enumerate(processes):
            number, ptitle, body, stores = proc_def[:4]
            proc_dashed = bool(proc_def[4]) if len(proc_def) > 4 else False
            x = columns[idx]
            process(
                ax,
                x,
                y,
                proc_w,
                proc_h,
                number,
                ptitle,
                body,
                dashed=proc_dashed,
                body_width=36,
                title_size=9.6,
            )

            n = len(stores)
            total_h = n * store_h + max(n - 1, 0) * store_gap
            center_y = y + proc_h / 2
            top_of_stack = center_y + total_h / 2
            sx = x + proc_w + store_gap_x
            for i, (snum, slabel, tables, mode) in enumerate(stores):
                sy = top_of_stack - store_h - i * (store_h + store_gap)
                store(
                    ax,
                    sx,
                    sy,
                    store_w,
                    store_h,
                    snum,
                    slabel,
                    tables,
                    title_size=7.2,
                    table_size=6.3,
                )
                if n == 1:
                    py = y + proc_h / 2
                else:
                    py = y + proc_h - 0.38 - i * ((proc_h - 0.76) / (n - 1))
                sy_center = sy + store_h / 2
                start = (x + proc_w, py)
                end = (sx, sy_center)
                if mode == "R":
                    arrow(ax, end, start, "R", label_pos=0.80, label_offset=(0.0, 0.11), fontsize=6.2, lw=0.95)
                elif mode == "W":
                    arrow(ax, start, end, "W", label_pos=0.15, label_offset=(0.0, 0.11), fontsize=6.2, lw=0.95)
                else:
                    arrow(ax, end, start, "R/W", both=True, label_pos=0.80, label_offset=(0.0, 0.11), fontsize=6.2, lw=0.95)

    draw_process_group(top_processes, top_proc_y)
    draw_process_group(bottom_processes, bottom_proc_y)

    for idx, (number, *_) in enumerate(top_processes):
        x = columns[idx] + proc_w / 2
        arrow(ax, (x, bar_y + bar_h), (x, top_proc_y), "request / response", both=True, label_pos=0.50, label_offset=(0.0, 0.0), fontsize=6.9, lw=1.0)
    for idx, (number, *_) in enumerate(bottom_processes):
        x = columns[idx] + proc_w / 2
        arrow(ax, (x, bar_y), (x, bottom_proc_y + proc_h), "request / response", both=True, label_pos=0.50, label_offset=(0.0, 0.0), fontsize=6.9, lw=1.0)

    note_box(ax, 0.45, 0.12, 23.1, 0.95, note_title, note_lines)

    fig.savefig(OUT / filename, dpi=300, facecolor=BG, bbox_inches="tight", pad_inches=0.15)
    plt.close(fig)


def draw_member():
    role_page(
        "03_dfd_per_role_member.png",
        "Figure 3A. Level 1 DFD - Member Role",
        "Member-centred view of the Flutter app and the surviving legacy web pages. In-scope membership/RFID flows are solid; fitness and coaching modules are legacy.",
        "MEMBER - mobile app + member web portal (external entity)",
        "Mobile: dashboard, membership, plans, payments, check-ins, profile, renewal banner. Web: legacy dashboard, workouts, progress, body metrics, premium coach pages.",
        [
            (
                "1.0",
                "Register / sign in",
                "Use a single-use access code (email/password) or exchange a Google ID token. The app stores the 30-day bearer token in memory.",
                [
                    ("1.1", "Access codes", "access_codes", "RW"),
                    ("1.2", "User accounts", "users", "RW"),
                    ("1.3", "API tokens", "api_tokens", "RW"),
                ],
            ),
            (
                "2.0",
                "View membership & plans",
                "Read the current tier/expiry and the active plan catalog. Prices are always read from the server; the client never supplies an amount.",
                [
                    ("2.1", "User profile", "users", "R"),
                    ("2.2", "Plan catalog", "membership_plans", "R"),
                    ("2.3", "Latest paid expiry", "payments", "R"),
                ],
            ),
            (
                "3.0",
                "Pay / renew membership",
                "Choose Plan creates a Xendit invoice; the paid webhook sets status/expiry. The Renew sheet also submits a GCash/bank reference plus optional proof as pending for staff approval.",
                [
                    ("3.1", "Plan price / duration", "membership_plans", "R"),
                    ("3.2", "Payment records", "payments", "RW"),
                    ("3.3", "Tier update", "users", "W"),
                ],
            ),
        ],
        [
            (
                "4.0",
                "Payment / visit history + banner",
                "Mobile reads payments and granted check-ins; the banner is derived from days_until_payment. Staff renewal notices are written to messages but are not read by the app.",
                [
                    ("4.1", "Payment history", "payments", "R"),
                    ("4.2", "Entry / exit logs", "access_logs", "R"),
                    ("4.3", "User expiry", "users", "R"),
                ],
            ),
            (
                "5.0",
                "Fitness & nutrition (legacy)",
                "Mobile and web still expose workout logging, body metrics, progress, nutrition plans, food logs, and OpenFoodFacts barcode lookup. Capstone 1 excludes these.",
                [
                    ("5.1", "Workout logs", "workout_logs", "RW"),
                    ("5.2", "Body metrics", "body_metrics", "RW"),
                    ("5.3", "Nutrition plans", "nutrition_plans", "RW"),
                    ("5.4", "Food logs / products", "food_logs | food_products", "RW"),
                ],
            ),
            (
                "6.0",
                "Premium coach access (legacy)",
                "Premium members can view coach plans, schedules, and messages in the old web portal. This is outside the Capstone 1 scope and is not in the mobile drawer.",
                [
                    ("6.1", "Messages", "messages", "RW"),
                    ("6.2", "Workout plans", "workout_plans", "R"),
                    ("6.3", "Coach schedule", "coach_schedule", "R"),
                    ("6.4", "Nutrition plans", "nutrition_plans", "R"),
                ],
            ),
        ],
        [
            "External systems used by this role: Xendit (3.0), Google Identity (1.0), OpenFoodFacts (5.0, legacy).",
            "PB-11 gap: the expired banner has no Renew button (renewal_reminder_banner.dart:49-64); the warning state does.",
            "Premium tier and coach modules remain in code but are excluded by Capstone 1 Section I.c and the FitX Technical Documentation.",
        ],
    )


def draw_admin():
    role_page(
        "03_dfd_per_role_admin.png",
        "Figure 3B. Level 1 DFD - Admin Role",
        "Admin-centred view of the /staff panel. Admin bypasses RBAC and can use every module; the verification trail is shown on each process.",
        "ADMIN - staff web panel (full access)",
        "Dashboard, member records, payments/plans, RFID enrollment, access codes, kiosk oversight, analytics, settings, and staff accounts/permissions.",
        [
            (
                "1.0",
                "Sign in and resolve access",
                "Staff login accepts admin/staff only, uses CSRF and 5-attempt IP throttling, regenerates the session, and loads role/permission context from gym_settings.",
                [
                    ("1.1", "Admin / staff accounts", "users", "R"),
                    ("1.2", "Failed attempts", "login_attempts", "RW"),
                    ("1.3", "RBAC settings", "gym_settings", "R"),
                ],
            ),
            (
                "2.0",
                "Manage members + notices",
                "Search/filter active, expiring, expired, or no-payment members; create walk-in members; open a profile drawer; notify a member with a renewal message; delete a member.",
                [
                    ("2.1", "Member records", "users", "RW"),
                    ("2.2", "Paid status / expiry", "payments", "R"),
                    ("2.3", "Visit history", "access_logs", "R"),
                    ("2.4", "Renewal notices", "messages", "W"),
                ],
            ),
            (
                "3.0",
                "Payments, plans & pricing",
                "Approve pending proof-of-payment, record a walk-in payment immediately, extend expiry from the plan duration, and maintain membership_plans plus mirrored settings.",
                [
                    ("3.1", "Payment records", "payments", "RW"),
                    ("3.2", "Plans & prices", "membership_plans", "RW"),
                    ("3.3", "Payer tier / expiry", "users", "RW"),
                    ("3.4", "Mirrored prices", "gym_settings", "RW"),
                ],
            ),
        ],
        [
            (
                "4.0",
                "RFID enrollment & codes",
                "Assign a unique RFID card to a member; generate, list, and inspect single-use access codes. Access-code generation is exposed through an admin-only API.",
                [
                    ("4.1", "RFID assignment", "users", "RW"),
                    ("4.2", "Sign-up codes", "access_codes", "RW"),
                    ("4.3", "Code redemption", "access_codes | users", "R"),
                ],
            ),
            (
                "5.0",
                "Kiosk + live dashboard",
                "The kiosk page captures USB-reader keystrokes and posts to api_admin_checkin.php. The dashboard shows occupancy, today's check-ins, pending payments, and manual check-out.",
                [
                    ("5.1", "Access logs", "access_logs", "RW"),
                    ("5.2", "Membership validity", "payments", "R"),
                    ("5.3", "Member names / cards", "users", "R"),
                ],
            ),
            (
                "6.0",
                "Analytics, settings & staff",
                "Registration/revenue/workout trends, CSV/report exports, gym info, GCash/bank details, pricing, staff account creation/deletion, and staff permissions.",
                [
                    ("6.1", "Revenue / payments", "payments", "R"),
                    ("6.2", "Members", "users", "RW"),
                    ("6.3", "Visit metrics", "access_logs", "R"),
                    ("6.4", "Legacy workout trend", "workout_logs", "R"),
                    ("6.5", "Settings / permissions", "gym_settings", "RW"),
                ],
            ),
        ],
        [
            "External entity: the RFID Kiosk / USB reader feeds process 5.0. Xendit paid webhooks write directly to payments, so they appear in this role without an admin action.",
            "The admin role is the only role that can call api_admin_checkin.php and api_generate_access_code.php; staff pages expose the same screens but the APIs return HTTP 401.",
        ],
        note_title="Verified admin notes",
    )


def draw_staff():
    role_page(
        "03_dfd_per_role_staff.png",
        "Figure 3C. Level 1 DFD - Staff Role",
        "Staff-centred view of the permission-scoped panel. Solid edges show the intended RBAC flows; the dashed process marks the kiosk path that currently fails for staff.",
        "STAFF - staff web panel (permission-scoped)",
        "Defaults: members, check-ins, workouts, messages = allowed; payments, reports, settings = blocked until an admin switches them on.",
        [
            (
                "1.0",
                "Sign in + resolve RBAC",
                "Sign in at /staff/login.php. Staff membership is checked against gym_settings; the sidebar and pages call staff_can_access() before rendering modules.",
                [
                    ("1.1", "Staff accounts", "users", "R"),
                    ("1.2", "Failed attempts", "login_attempts", "RW"),
                    ("1.3", "staff_allow_* flags", "gym_settings", "R"),
                ],
            ),
            (
                "2.0",
                "Manage members + notices",
                "Allowed by default. Create walk-in members, filter active/expiring/expired, open the profile drawer, and insert a renewal notice into messages.",
                [
                    ("2.1", "Member records", "users", "RW"),
                    ("2.2", "Paid status / expiry", "payments", "R"),
                    ("2.3", "Visit history", "access_logs", "R"),
                    ("2.4", "Renewal notices", "messages", "W"),
                ],
            ),
            (
                "3.0",
                "Process payments (if allowed)",
                "Default is blocked. When staff_allow_payments=1, staff can approve pending payments and record walk-in payments; both extend expiry immediately.",
                [
                    ("3.1", "Pending / paid", "payments", "RW"),
                    ("3.2", "Plan price / duration", "membership_plans", "R"),
                    ("3.3", "Payer expiry", "users", "RW"),
                ],
            ),
        ],
        [
            (
                "4.0",
                "RFID + access-code list",
                "RFID enrollment writes users.rfid_card_id directly. The access-code page renders, but its Generate action calls an admin-only API and receives HTTP 401 for staff.",
                [
                    ("4.1", "RFID assignment", "users", "RW"),
                    ("4.2", "Access codes", "access_codes", "R"),
                ],
            ),
            (
                "5.0",
                "Kiosk operation (blocked)",
                "The kiosk page is visible with staff_allow_checkins=1, but api_admin_checkin.php requires role=admin. Every tap therefore fails with HTTP 401 for a pure staff account.",
                [
                    ("5.1", "Access logs", "access_logs", "RW"),
                    ("5.2", "Membership validity", "payments", "R"),
                    ("5.3", "Member cards", "users", "R"),
                ],
                True,
            ),
            (
                "6.0",
                "Reports, settings & profile",
                "Reports require staff_allow_reports; settings is read/write only when staff_allow_settings=1 and financial/pricing fields remain admin-only. Profile update is self-service.",
                [
                    ("6.1", "Revenue / payments", "payments", "R"),
                    ("6.2", "Members", "users", "RW"),
                    ("6.3", "Visit metrics", "access_logs", "R"),
                    ("6.4", "Workout trend", "workout_logs", "R"),
                    ("6.5", "Settings / permissions", "gym_settings", "RW"),
                ],
            ),
        ],
        [
            "Verified RBAC/API mismatch: staff/admin_checkin.php and admin_access_codes.php allow staff, but api_admin_checkin.php:5 and api_generate_access_code.php:5 require role=admin.",
            "staff/admin.php manual check-out POST checks only CSRF, not staff_allow_checkins, so any signed-in staff account can close a visit from the dashboard.",
            "The Chapter 4 draft lists Member, Admin, and RFID Kiosk only; the Staff role is implemented in code and should be documented or removed.",
        ],
        note_title="Verified staff notes",
    )


def draw_coach():
    role_page(
        "03_dfd_per_role_coach.png",
        "Figure 3D. Level 1 DFD - Coach Role (legacy, out of scope)",
        "Coach-centred view retained for completeness because coach accounts, pages, and tables still exist. Capstone 1 excludes coaching; Chapter 4 lists no Coach entity.",
        "COACH - legacy web portal (out of scope)",
        "Separate role check on every coach page. Coach accounts are not created by public registration; four coach rows remain in users.",
        [
            (
                "1.0",
                "Coach sign-in & schedule",
                "Public login.php accepts coach accounts and routes them to coach_dashboard.php. Coach profile edits bio, specialties, password, and weekly availability.",
                [
                    ("1.1", "Coach account", "users", "RW"),
                    ("1.2", "Weekly schedule", "coach_schedule", "RW"),
                ],
            ),
            (
                "2.0",
                "View assigned clients",
                "Lists members mapped through users.coach_id and shows their current plan and recent activity.",
                [
                    ("2.1", "Coach / member mapping", "users", "R"),
                    ("2.2", "Assigned plans", "workout_plans", "R"),
                    ("2.3", "Recent workouts", "workout_logs", "R"),
                ],
            ),
            (
                "3.0",
                "Manage workout plans",
                "Create, edit, and delete structured workout plans for assigned clients; plans feed the member's legacy My Plan page.",
                [
                    ("3.1", "Workout plans", "workout_plans", "RW"),
                    ("3.2", "Member lookup", "users", "R"),
                ],
            ),
        ],
        [
            (
                "4.0",
                "Manage nutrition plans",
                "Create and edit calorie/macro targets and notes for a member. These plans are consumed by the legacy member plan page and the mobile nutrition screen.",
                [
                    ("4.1", "Nutrition plans", "nutrition_plans", "RW"),
                    ("4.2", "Member lookup", "users", "R"),
                ],
            ),
            (
                "5.0",
                "Message clients",
                "Coach and member exchange rows in messages. The mobile drawer has no coach/message section, so this is effectively a web-only legacy flow.",
                [
                    ("5.1", "Messages", "messages", "RW"),
                    ("5.2", "Recipients", "users", "R"),
                ],
            ),
            (
                "6.0",
                "Review client progress",
                "Read body measurements and workout logs for an assigned client. No attendance or RFID data is exposed on coach pages.",
                [
                    ("6.1", "Body metrics", "body_metrics", "R"),
                    ("6.2", "Workout logs", "workout_logs", "R"),
                    ("6.3", "Client mapping", "users", "R"),
                ],
            ),
        ],
        [
            "Out-of-scope marker: Capstone 1 Section I.c excludes fitness coaching, personalized workout programming, and nutrition planning.",
            "The FitX Technical Documentation says these tables are retained from an earlier coaching project and the final system does not use them; the current mobile app and root web pages still call them.",
            "Recommended documentation action: either remove/mark this role clearly in the final manuscript, or restore it to scope and update Chapter 4's external entities.",
        ],
        note_title="Scope note",
    )


def main():
    draw_context()
    draw_auth()
    draw_member()
    draw_admin()
    draw_staff()
    draw_coach()
    print("Wrote:", sorted(p.name for p in OUT.glob("*.png")))


if __name__ == "__main__":
    main()
