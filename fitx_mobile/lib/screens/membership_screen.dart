import 'dart:convert';

import 'package:flutter/material.dart';
import 'package:url_launcher/url_launcher.dart';

import '../config/api_client.dart';
import '../models/user_metrics.dart';
import '../theme/app_theme.dart';
import '../widgets/membership_card.dart';
import '../widgets/membership_plans_carousel.dart';
import '../widgets/renewal_reminder_banner.dart';
import 'payments_screen.dart';

/// Membership & Rates page — current membership summary on top,
/// list of available plans below.
class MembershipScreen extends StatefulWidget {
  const MembershipScreen({super.key, required this.metrics});

  final UserMetrics metrics;

  @override
  State<MembershipScreen> createState() => _MembershipScreenState();
}

class _MembershipScreenState extends State<MembershipScreen> {
  List<MembershipPlan> _plans = const [];
  bool _isLoading = true;
  bool _isCreatingPayment = false;
  String? _error;

  @override
  void initState() {
    super.initState();
    _fetchPlans();
  }

  Future<List<MembershipPlan>?> _getPlans() async {
    try {
      final response = await ApiClient.get(
        'api_get_membership_plans.php',
        timeout: const Duration(seconds: 8),
      );
      if (response.statusCode != 200) return null;
      final data = jsonDecode(response.body);
      if (data is! Map || data['success'] != true || data['plans'] is! List) {
        return null;
      }
      return (data['plans'] as List)
          .whereType<Map<String, dynamic>>()
          .map(MembershipPlan.fromJson)
          .toList();
    } catch (_) {
      return null;
    }
  }

  Future<void> _fetchPlans() async {
    setState(() {
      _isLoading = true;
      _error = null;
    });

    final plans = await _getPlans();

    if (!mounted) return;
    setState(() {
      _isLoading = false;
      if (plans != null) {
        _plans = plans;
        _error = plans.isEmpty
            ? 'No membership plans are available right now.'
            : null;
      } else {
        _plans = const [];
        _error = 'Unable to load membership plans. Check your connection and try again.';
      }
    });
  }

  void _openPayments() {
    Navigator.of(context).push(
      MaterialPageRoute(
        builder: (_) => PaymentsScreen(userId: widget.metrics.userId ?? 0),
      ),
    );
  }

  /// Creates a Xendit invoice for the selected plan, then opens the hosted
  /// checkout page so the member can pay via GCash, Maya, QR Ph, or card.
  Future<void> _choosePlan(MembershipPlan plan) async {
    if (_isCreatingPayment) return;

    final userId = widget.metrics.userId ?? 0;
    if (userId <= 0) {
      _showPaymentError(
        'Unable to identify your account. Please sign in again.',
      );
      return;
    }

    setState(() => _isCreatingPayment = true);

    try {
      final response = await ApiClient.post('api_create_payment.php', {
        'user_id': userId,
        'plan_name': plan.planName,
        'amount': plan.price,
      }, timeout: const Duration(seconds: 40));

      Map<String, dynamic>? data;
      try {
        final decoded = jsonDecode(response.body);
        if (decoded is Map<String, dynamic>) {
          data = decoded;
        }
      } catch (_) {
        data = null;
      }

      final invoiceUrl = data?['invoice_url']?.toString();
      if (response.statusCode == 200 &&
          data?['status'] == 'success' &&
          invoiceUrl != null &&
          invoiceUrl.isNotEmpty) {
        var opened = false;
        try {
          opened = await launchUrl(
            Uri.parse(invoiceUrl),
            mode: LaunchMode.externalApplication,
          );
        } catch (_) {
          opened = false;
        }
        if (!mounted) return;
        if (!opened) {
          _showPaymentError('Could not open the Xendit payment page.');
        }
        return;
      }

      if (!mounted) return;
      _showPaymentError(
        data?['message']?.toString() ??
            'Unable to create the payment. Please try again.',
      );
    } catch (_) {
      if (!mounted) return;
      _showPaymentError(
        'Could not connect to the payment server. Please try again.',
      );
    } finally {
      if (mounted) {
        setState(() => _isCreatingPayment = false);
      }
    }
  }

  void _showPaymentError(String message) {
    ScaffoldMessenger.of(context)
      ..hideCurrentSnackBar()
      ..showSnackBar(SnackBar(content: Text(message)));
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(title: const Text('Membership')),
      body: RefreshIndicator(
        onRefresh: _fetchPlans,
        child: ListView(
          physics: const AlwaysScrollableScrollPhysics(),
          padding: const EdgeInsets.all(16),
          children: [
            // 1. Active membership summary.
            RenewalReminderBanner(metrics: widget.metrics),
            MembershipCard(metrics: widget.metrics),
            const SizedBox(height: 12),

            // 2. Payments history button.
            SizedBox(
              width: double.infinity,
              child: OutlinedButton.icon(
                onPressed: () => _openPayments(),
                icon: const Icon(Icons.payment_outlined),
                label: const Text('View Payments History'),
                style: OutlinedButton.styleFrom(
                  padding: const EdgeInsets.symmetric(vertical: 14),
                  shape: RoundedRectangleBorder(
                    borderRadius: BorderRadius.circular(12),
                  ),
                ),
              ),
            ),
            const SizedBox(height: 24),

            // 3. Plans & rates header.
            Row(
              mainAxisAlignment: MainAxisAlignment.spaceBetween,
              children: [
                Text(
                  'Available Membership Plans & Rates',
                  style: Theme.of(context).textTheme.titleMedium
                      ?.copyWith(fontWeight: FontWeight.bold),
                ),
                if (_error != null && !_isLoading)
                  TextButton.icon(
                    onPressed: _fetchPlans,
                    style: TextButton.styleFrom(
                      padding: const EdgeInsets.symmetric(horizontal: 8),
                      minimumSize: Size.zero,
                      tapTargetSize: MaterialTapTargetSize.shrinkWrap,
                    ),
                    icon: const Icon(Icons.refresh, size: 14),
                    label: const Text('Retry'),
                  ),
              ],
            ),
            const SizedBox(height: 12),

            // 4. Dynamic plan list — prices always come from the server.
            if (_isLoading)
              ...List.generate(
                3,
                (_) => const Padding(
                  padding: EdgeInsets.only(bottom: 12),
                  child: _PlanCardSkeleton(),
                ),
              )
            else if (_error != null)
              _PlanLoadError(message: _error!, onRetry: _fetchPlans)
            else
              ..._plans.map(
                (plan) => Padding(
                  padding: const EdgeInsets.only(bottom: 12),
                  child: _PlanRateCard(
                    plan: plan,
                    onChoose: () => _choosePlan(plan),
                  ),
                ),
              ),
          ],
        ),
      ),
    );
  }
}

/// Simple vertical plan/rate card.
class _PlanRateCard extends StatelessWidget {
  const _PlanRateCard({required this.plan, required this.onChoose});

  final MembershipPlan plan;
  final VoidCallback onChoose;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    return Card(
      margin: EdgeInsets.zero,
      shape: RoundedRectangleBorder(
        borderRadius: BorderRadius.circular(16),
        side: BorderSide(color: theme.dividerColor),
      ),
      child: Padding(
        padding: const EdgeInsets.all(20),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text(
              plan.planName,
              style: theme.textTheme.titleLarge?.copyWith(
                fontWeight: FontWeight.bold,
              ),
            ),
            const SizedBox(height: 8),
            Row(
              crossAxisAlignment: CrossAxisAlignment.baseline,
              textBaseline: TextBaseline.alphabetic,
              children: [
                Text(
                  formatPlanPrice(plan.price),
                  style: theme.textTheme.headlineSmall?.copyWith(
                    color: AppColors.accent,
                    fontWeight: FontWeight.bold,
                  ),
                ),
                const SizedBox(width: 6),
                Text(
                  '/ ${plan.durationDays} day${plan.durationDays == 1 ? '' : 's'}',
                  style: theme.textTheme.bodyMedium?.copyWith(
                    color: theme.colorScheme.onSurfaceVariant,
                  ),
                ),
              ],
            ),
            const SizedBox(height: 16),
            SizedBox(
              width: double.infinity,
              child: ElevatedButton(
                onPressed: onChoose,
                style: ElevatedButton.styleFrom(
                  backgroundColor: AppColors.accent,
                  foregroundColor: Colors.white,
                  padding: const EdgeInsets.symmetric(vertical: 14),
                  shape: RoundedRectangleBorder(
                    borderRadius: BorderRadius.circular(12),
                  ),
                ),
                child: const Text(
                  'Choose Plan',
                  style: TextStyle(fontWeight: FontWeight.bold),
                ),
              ),
            ),
          ],
        ),
      ),
    );
  }
}

/// Shown when the server rates cannot be loaded. No local fallback prices
/// are displayed so the app never quotes an outdated amount.
class _PlanLoadError extends StatelessWidget {
  const _PlanLoadError({required this.message, required this.onRetry});

  final String message;
  final VoidCallback onRetry;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    return Card(
      margin: EdgeInsets.zero,
      child: Padding(
        padding: const EdgeInsets.all(20),
        child: Column(
          children: [
            Icon(
              Icons.cloud_off_outlined,
              size: 36,
              color: theme.colorScheme.onSurfaceVariant,
            ),
            const SizedBox(height: 8),
            Text(
              message,
              textAlign: TextAlign.center,
              style: theme.textTheme.bodyMedium?.copyWith(
                color: theme.colorScheme.onSurfaceVariant,
              ),
            ),
            const SizedBox(height: 8),
            TextButton.icon(
              onPressed: onRetry,
              icon: const Icon(Icons.refresh),
              label: const Text('Try again'),
            ),
          ],
        ),
      ),
    );
  }
}

/// Skeleton placeholder shown while plans are loading.
class _PlanCardSkeleton extends StatelessWidget {
  const _PlanCardSkeleton();

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final baseColor = theme.brightness == Brightness.dark
        ? Colors.grey[800]!
        : Colors.grey[200]!;
    Widget bar(double width, double height) => Container(
      width: width,
      height: height,
      decoration: BoxDecoration(
        color: baseColor,
        borderRadius: BorderRadius.circular(4),
      ),
    );
    return Card(
      margin: EdgeInsets.zero,
      child: Padding(
        padding: const EdgeInsets.all(20),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Row(
              children: [
                const SizedBox(
                  width: 18,
                  height: 18,
                  child: CircularProgressIndicator(strokeWidth: 2),
                ),
                const SizedBox(width: 8),
                Text(
                  'Loading plans…',
                  style: theme.textTheme.bodySmall?.copyWith(
                    color: theme.colorScheme.onSurfaceVariant,
                  ),
                ),
              ],
            ),
            const SizedBox(height: 16),
            bar(140, 22),
            const SizedBox(height: 8),
            bar(110, 28),
          ],
        ),
      ),
    );
  }
}
